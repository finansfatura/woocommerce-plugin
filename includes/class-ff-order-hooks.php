<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * The order lifecycle, in the order the API wants it:
 *
 *   1. SALE  — pushed as soon as the order is paid. It feeds turnover, the
 *      current account and stock, and it survives a failed invoice attempt.
 *   2. INVOICE — issued on top of that sale, automatically when the order
 *      completes (if the merchant left it on) or from the "Fatura Kes" button.
 *
 *   3. REFUND — recorded as a return WITHOUT an invoice. Returns are messy
 *      (partial, disputed, cancelled), so no IADE document is ever issued from
 *      here; the merchant approves it in the Finansfatura panel.
 *
 * The button never skips step 1: it creates the missing sale first, then
 * invoices it. Pressing it is a request for a document, not a request to
 * bypass the sale.
 *
 * Retries lean on Action Scheduler (WooCommerce ships it) and only fire for
 * failures the API marked retryable — a rejected payload is not worth
 * re-sending unchanged.
 *
 * 409 "isleniyor": ayni siparis o an baska bir istekte (ikinci kanca, cift
 * tik) isleniyor. Hata degil — not "basarisiz" yazilmaz, deneme hakki yanmaz,
 * bir dakika sonra yeniden sorulur ve "zaten aktarildi" cevabi meta'yi doldurur.
 */
class FF_Order_Hooks
{
    public const RETRY_HOOK = 'ff_retry_issue';
    public const RETRY_SALE_HOOK = 'ff_retry_sale';
    public const MAX_RETRIES = 3;
    public const IN_PROGRESS_DELAY = 60;
    /** Sunucu takili isi 10 dk'da birakiyor; 20 dk sonra saticiya birak. */
    public const MAX_IN_PROGRESS_WAITS = 20;

    public static function boot(): void
    {
        add_action('woocommerce_order_status_processing', [__CLASS__, 'on_paid'], 20, 1);
        add_action('woocommerce_order_status_completed', [__CLASS__, 'on_completed'], 20, 1);
        add_action('woocommerce_order_refunded', [__CLASS__, 'on_refunded'], 20, 2);
        add_action(self::RETRY_HOOK, [__CLASS__, 'on_retry'], 10, 2);
        add_action(self::RETRY_SALE_HOOK, [__CLASS__, 'on_retry_sale'], 10, 1);

        if (is_admin()) {
            add_action('add_meta_boxes', [__CLASS__, 'register_meta_box']);
            add_action('wp_ajax_ff_manual_issue', [__CLASS__, 'ajax_manual_issue']);
            add_action('wp_ajax_ff_sync_sale', [__CLASS__, 'ajax_sync_sale']);
            add_action('wp_ajax_ff_refresh_status', [__CLASS__, 'ajax_refresh_status']);
            add_action('admin_enqueue_scripts', [__CLASS__, 'enqueue_admin']);
            // Server-side download proxy — keeps the API key out of the
            // browser. WP admin hits ?action=ff_download_invoice and the
            // plugin streams the binary back, never exposing the credential.
            add_action('admin_post_ff_download_invoice', [__CLASS__, 'admin_post_download']);
        }
    }

    public static function enqueue_admin($hook): void
    {
        if (strpos((string) $hook, 'post.php') === false && strpos((string) $hook, 'wc-orders') === false) {
            return;
        }
        wp_enqueue_script('ff-admin', FF_PLUGIN_URL . 'assets/admin.js', ['jquery'], FF_PLUGIN_VERSION, true);
        wp_enqueue_style('ff-admin', FF_PLUGIN_URL . 'assets/admin.css', [], FF_PLUGIN_VERSION);
        wp_localize_script('ff-admin', 'FFAdmin', [
            'ajaxUrl' => admin_url('admin-ajax.php'),
            'nonce'   => wp_create_nonce('ff_admin'),
            'i18n'    => [
                'working' => __('İşleniyor…', 'finansfatura-for-woocommerce'),
                'failed'  => __('İşlem başarısız.', 'finansfatura-for-woocommerce'),
                'success' => __('Tamam.', 'finansfatura-for-woocommerce'),
            ],
        ]);
    }

    /** Payment landed → the sale exists from here on. */
    public static function on_paid(int $order_id): void
    {
        if (!FF_Settings::is_enabled('auto_sale')) {
            return;
        }
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }
        $txn = self::ensure_sale($order);
        if (is_wp_error($txn)) {
            self::maybe_retry($order, null, $txn, self::RETRY_SALE_HOOK);
        }
    }

    /** Order completed → sale (if the store skipped "processing") + invoice. */
    public static function on_completed(int $order_id): void
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }
        $invoice = FF_Settings::is_enabled('auto_invoice') && FF_Order_Meta::get($order, FF_Order_Meta::INVOICE_ID) === '';
        if (FF_Settings::is_enabled('auto_sale')) {
            $txn = self::ensure_sale($order);
            // Fatura adimi kendi denemesini kuruyor; yalniz satis varsa burada.
            if (is_wp_error($txn) && !$invoice) {
                self::maybe_retry($order, null, $txn, self::RETRY_SALE_HOOK);
            }
        }
        if ($invoice) {
            self::issue_invoice($order);
        }
    }

    public static function on_refunded(int $order_id, int $refund_id): void
    {
        if (!FF_Settings::is_enabled('auto_issue_iade_on_refund')) {
            return;
        }
        $order  = wc_get_order($order_id);
        $refund = wc_get_order($refund_id);
        if ($order && $refund instanceof WC_Order_Refund) {
            self::send_refund($order, $refund);
        }
    }

    public static function on_retry(int $order_id, int $refund_id): void
    {
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }
        $refund = $refund_id ? wc_get_order($refund_id) : null;
        if ($refund_id) {
            // Silinmis iade icin yapacak is yok; siparise fatura KESILMEZ.
            if ($refund instanceof WC_Order_Refund) {
                self::send_refund($order, $refund);
            }
            return;
        }
        // Bu arada kesildiyse (elle, ya da "isleniyor" diyen kazanan istekle)
        // tekrar kesmeye gerek yok.
        if (FF_Order_Meta::get($order, FF_Order_Meta::INVOICE_ID) !== '') {
            return;
        }
        self::issue_invoice($order);
    }

    /** Yalniz satis adimi icin yeniden deneme (fatura otomatik degilse). */
    public static function on_retry_sale(int $order_id): void
    {
        $order = wc_get_order($order_id);
        if (!$order || FF_Order_Meta::get($order, FF_Order_Meta::TRANSACTION_ID) !== '') {
            return;
        }
        $txn = self::ensure_sale($order);
        if (is_wp_error($txn)) {
            self::maybe_retry($order, null, $txn, self::RETRY_SALE_HOOK);
        }
    }

    /**
     * Step 1. Returns the sale's transaction id, or a WP_Error.
     *
     * Idempotent twice over: the stored id short-circuits the call, and the
     * API answers a repeat `external_id` with the same sale instead of a
     * duplicate.
     *
     * @return string|WP_Error
     */
    public static function ensure_sale(WC_Order $order)
    {
        $existing = FF_Order_Meta::get($order, FF_Order_Meta::TRANSACTION_ID);
        if ($existing !== '') {
            return $existing;
        }

        $payload = FF_Invoice_Mapper::sale($order);
        $client  = new FF_Api_Client();
        $resp    = $client->create_sale($payload);

        FF_Logger::write([
            'order_id'        => $order->get_id(),
            'idempotency_key' => $payload['external_id'],
            'payload'         => wp_json_encode($payload),
            'status'          => is_wp_error($resp) ? null : 200,
            'body'            => is_wp_error($resp) ? '' : wp_json_encode($resp),
            'error'           => is_wp_error($resp) ? $resp->get_error_message() : '',
        ]);

        if (is_wp_error($resp)) {
            if (!self::in_progress($resp)) {
                /* translators: %s: error message returned by the Finansfatura API */
                self::record_error($order, $resp, __('Finansfatura satış aktarımı başarısız: %s', 'finansfatura-for-woocommerce'));
            }
            return $resp;
        }

        $txn = (string) ($resp['transaction_id'] ?? '');
        // Satis id'siz bir 2xx beklenmiyor, ama gelirse fatura adimi satissiz
        // kesime kayardi — API artik onu reddediyor, SDK ise istisna atiyor.
        // Burada WP_Error'a cevirmek hatayi normal retry/hata yoluna sokar.
        if ($txn === '') {
            $err = new WP_Error('ff_no_transaction_id', __('Satış oluşturuldu ama id dönmedi.', 'finansfatura-for-woocommerce'));
            /* translators: %s: error message returned by the Finansfatura API */
            self::record_error($order, $err, __('Finansfatura satış aktarımı başarısız: %s', 'finansfatura-for-woocommerce'));
            return $err;
        }
        FF_Order_Meta::bulk_set($order, [
            FF_Order_Meta::TRANSACTION_ID => $txn,
            FF_Order_Meta::LAST_ERROR     => '',
            FF_Order_Meta::WAIT_COUNT     => '0',
        ]);
        $order->save();

        if (empty($resp['already_imported'])) {
            $order->add_order_note(__('Finansfatura: satış aktarıldı.', 'finansfatura-for-woocommerce'));
        }
        return $txn;
    }

    /**
     * Step 2. Always runs on top of a sale — when there isn't one yet, it is
     * created first.
     *
     * @return array|WP_Error
     */
    public static function issue_invoice(WC_Order $order)
    {
        $txn = self::ensure_sale($order);
        if (is_wp_error($txn)) {
            self::maybe_retry($order, null, $txn);
            return $txn;
        }

        $payload = FF_Invoice_Mapper::invoice($order, $txn);
        $key     = FF_Invoice_Mapper::idempotency_key($order);

        $client = new FF_Api_Client();
        $resp   = $client->issue($payload, $key);

        FF_Logger::write([
            'order_id'        => $order->get_id(),
            'refund_id'       => 0,
            'idempotency_key' => $key,
            'payload'         => wp_json_encode($payload),
            'status'          => is_wp_error($resp) ? null : 200,
            'body'            => is_wp_error($resp) ? '' : wp_json_encode($resp),
            'error'           => is_wp_error($resp) ? $resp->get_error_message() : '',
        ]);

        if (is_wp_error($resp)) {
            if (!self::in_progress($resp)) {
                /* translators: %s: error message returned by the Finansfatura API */
                self::record_error($order, $resp, __('Finansfatura hatası: %s', 'finansfatura-for-woocommerce'));
            }
            self::maybe_retry($order, null, $resp);
            return $resp;
        }

        FF_Order_Meta::bulk_set($order, [
            FF_Order_Meta::INVOICE_ID  => (string) ($resp['invoice_id'] ?? ''),
            FF_Order_Meta::ETTN        => (string) ($resp['ettn'] ?? ''),
            FF_Order_Meta::PDF_URL     => (string) ($resp['pdf_url'] ?? ''),
            FF_Order_Meta::STATUS      => (string) ($resp['status'] ?? ''),
            FF_Order_Meta::DOC_TYPE    => (string) ($payload['document_type'] ?? ''),
            FF_Order_Meta::RETRY_COUNT => '0',
            FF_Order_Meta::WAIT_COUNT  => '0',
            FF_Order_Meta::LAST_ERROR  => '',
        ]);
        $order->save();

        $order->add_order_note(sprintf(
            /* translators: 1: document type, 2: ETTN */
            __('Finansfatura: %1$s kesildi (ETTN: %2$s)', 'finansfatura-for-woocommerce'),
            (string) $payload['document_type'],
            (string) ($resp['ettn'] ?? '—')
        ));
        return $resp;
    }

    /**
     * Records the refund as a draft return. No document is issued and the
     * order's own invoice meta is left alone.
     *
     * @return array|WP_Error
     */
    public static function send_refund(WC_Order $order, WC_Order_Refund $refund)
    {
        // Sunucu, satisi olmayan iadeyi reddediyor: once satis.
        $txn = self::ensure_sale($order);
        if (is_wp_error($txn)) {
            self::maybe_retry($order, $refund, $txn);
            return $txn;
        }

        $payload = FF_Invoice_Mapper::refund($order, $refund);
        $client  = new FF_Api_Client();
        $resp    = $client->create_refund($payload);

        FF_Logger::write([
            'order_id'        => $order->get_id(),
            'refund_id'       => $refund->get_id(),
            'idempotency_key' => $payload['external_id'],
            'payload'         => wp_json_encode($payload),
            'status'          => is_wp_error($resp) ? null : 200,
            'body'            => is_wp_error($resp) ? '' : wp_json_encode($resp),
            'error'           => is_wp_error($resp) ? $resp->get_error_message() : '',
        ]);

        if (is_wp_error($resp)) {
            if (!self::in_progress($resp)) {
                /* translators: %s: error message returned by the Finansfatura API */
                self::record_error($order, $resp, __('Finansfatura iade aktarımı başarısız: %s', 'finansfatura-for-woocommerce'));
            }
            self::maybe_retry($order, $refund, $resp);
            return $resp;
        }

        FF_Order_Meta::bulk_set($order, [
            FF_Order_Meta::RETRY_COUNT => '0',
            FF_Order_Meta::WAIT_COUNT  => '0',
            FF_Order_Meta::LAST_ERROR  => '',
        ]);
        $order->save();
        if (empty($resp['already_imported'])) {
            $order->add_order_note(__('Finansfatura: iade taslak olarak aktarıldı. İade faturasını Finansfatura panelinde Satışlar > İadeler ekranından onaylayın.', 'finansfatura-for-woocommerce'));
        }
        return $resp;
    }

    /**
     * The invoice NUMBER is assigned by the provider after issuance, so it is
     * never in the issue response — the status endpoint is where it appears.
     *
     * @return array|WP_Error
     */
    public static function refresh_status(WC_Order $order)
    {
        $client = new FF_Api_Client();
        $resp = $client->order_status([FF_Invoice_Mapper::external_id($order)]);
        if (is_wp_error($resp)) {
            return $resp;
        }
        // Ids we never sent are simply absent, so match instead of taking [0].
        $wanted = FF_Invoice_Mapper::external_id($order);
        foreach ((array) ($resp['statuses'] ?? []) as $row) {
            if (($row['external_id'] ?? '') !== $wanted) {
                continue;
            }
            FF_Order_Meta::bulk_set($order, [
                FF_Order_Meta::STATUS         => (string) ($row['invoice_status'] ?? ''),
                FF_Order_Meta::INVOICE_ID     => (string) ($row['invoice_id'] ?? FF_Order_Meta::get($order, FF_Order_Meta::INVOICE_ID)),
                FF_Order_Meta::INVOICE_NUMBER => (string) ($row['invoice_number'] ?? ''),
                FF_Order_Meta::DOC_TYPE       => (string) ($row['document_type'] ?? FF_Order_Meta::get($order, FF_Order_Meta::DOC_TYPE)),
                FF_Order_Meta::PDF_URL        => (string) ($row['pdf_url'] ?? FF_Order_Meta::get($order, FF_Order_Meta::PDF_URL)),
            ]);
            $order->save();
            return $row;
        }
        return new WP_Error('ff_not_found', __('Bu sipariş Finansfatura tarafında bulunamadı.', 'finansfatura-for-woocommerce'));
    }

    private static function record_error(WC_Order $order, WP_Error $err, string $note_format): void
    {
        FF_Order_Meta::set($order, FF_Order_Meta::LAST_ERROR, $err->get_error_message());
        $order->save();
        $order->add_order_note(sprintf($note_format, $err->get_error_message()));
    }

    /**
     * Only failures the API called retryable (429 / 5xx / transport) come back.
     * A 400 will fail identically forever; the merchant has to fix the data.
     */
    private static function maybe_retry(WC_Order $order, ?WC_Order_Refund $refund, WP_Error $err, string $hook = self::RETRY_HOOK): void
    {
        if (self::in_progress($err)) {
            self::wait_in_progress($order, $refund, $err, $hook);
            return;
        }
        $data = $err->get_error_data();
        if (empty($data['retryable']) || !function_exists('as_schedule_single_action')) {
            return;
        }
        $count = (int) FF_Order_Meta::get($order, FF_Order_Meta::RETRY_COUNT, '0') + 1;
        FF_Order_Meta::set($order, FF_Order_Meta::RETRY_COUNT, (string) $count);
        $order->save();
        if ($count >= self::MAX_RETRIES) {
            return;
        }
        as_schedule_single_action(
            time() + (60 * 5 * $count),
            $hook,
            self::retry_args($order, $refund, $hook),
            'finansfatura'
        );
    }

    public static function in_progress(WP_Error $err): bool
    {
        $data = $err->get_error_data();
        return is_array($data) && !empty($data['in_progress']);
    }

    /**
     * "Isleniyor": bir dakika sonra yeniden sor. Deneme hakki (RETRY_COUNT)
     * yanmaz, not yalniz ilk seferde dusulur. Sunucu takili isi 10 dakikada
     * biraktigi icin sinirsiz degil: MAX_IN_PROGRESS_WAITS sonra saticiya kalir.
     */
    private static function wait_in_progress(WC_Order $order, ?WC_Order_Refund $refund, WP_Error $err, string $hook): void
    {
        $waits = (int) FF_Order_Meta::get($order, FF_Order_Meta::WAIT_COUNT, '0') + 1;
        FF_Order_Meta::set($order, FF_Order_Meta::WAIT_COUNT, (string) $waits);
        if ($waits > self::MAX_IN_PROGRESS_WAITS) {
            FF_Order_Meta::set($order, FF_Order_Meta::LAST_ERROR, __('Finansfatura bu siparişi uzun süredir işliyor. "Durumu yenile" ile kontrol edin, gerekirse tekrar deneyin.', 'finansfatura-for-woocommerce'));
            $order->save();
            return;
        }
        $order->save();
        if ($waits === 1) {
            $order->add_order_note($err->get_error_message());
        }
        if (!function_exists('as_schedule_single_action')) {
            return;
        }
        $args = self::retry_args($order, $refund, $hook);
        if (function_exists('as_has_scheduled_action') && as_has_scheduled_action($hook, $args, 'finansfatura')) {
            return;
        }
        as_schedule_single_action(time() + self::IN_PROGRESS_DELAY, $hook, $args, 'finansfatura');
    }

    /** @return array<int,int> */
    private static function retry_args(WC_Order $order, ?WC_Order_Refund $refund, string $hook): array
    {
        return $hook === self::RETRY_SALE_HOOK
            ? [$order->get_id()]
            : [$order->get_id(), $refund ? $refund->get_id() : 0];
    }

    public static function register_meta_box(): void
    {
        $screens = ['shop_order', 'woocommerce_page_wc-orders'];
        foreach ($screens as $screen) {
            add_meta_box(
                'ff_invoice_box',
                __('Finansfatura', 'finansfatura-for-woocommerce'),
                [__CLASS__, 'render_meta_box'],
                $screen,
                'side',
                'default'
            );
        }
    }

    public static function render_meta_box($post_or_order): void
    {
        $order_id = $post_or_order instanceof WP_Post ? (int) $post_or_order->ID : (int) $post_or_order->get_id();
        $order = wc_get_order($order_id);
        if (!$order) {
            return;
        }
        $txn        = FF_Order_Meta::get($order, FF_Order_Meta::TRANSACTION_ID);
        $invoice_id = FF_Order_Meta::get($order, FF_Order_Meta::INVOICE_ID);
        $number     = FF_Order_Meta::get($order, FF_Order_Meta::INVOICE_NUMBER);
        $ettn       = FF_Order_Meta::get($order, FF_Order_Meta::ETTN);
        $status     = FF_Order_Meta::get($order, FF_Order_Meta::STATUS);
        $last_error = FF_Order_Meta::get($order, FF_Order_Meta::LAST_ERROR);
        ?>
        <div class="ff-meta-box" data-order-id="<?php echo esc_attr((string) $order_id); ?>">
            <p>
                <strong><?php esc_html_e('Satış', 'finansfatura-for-woocommerce'); ?>:</strong>
                <?php echo $txn !== ''
                    ? esc_html__('aktarıldı', 'finansfatura-for-woocommerce')
                    : esc_html__('aktarılmadı', 'finansfatura-for-woocommerce'); ?>
            </p>
            <?php if ($invoice_id !== ''): ?>
                <p><strong><?php esc_html_e('Durum', 'finansfatura-for-woocommerce'); ?>:</strong> <?php echo esc_html($status); ?></p>
                <?php if ($number !== ''): ?>
                    <p><strong><?php esc_html_e('Fatura no', 'finansfatura-for-woocommerce'); ?>:</strong> <code><?php echo esc_html($number); ?></code></p>
                <?php endif; ?>
                <p><strong>ETTN:</strong> <code><?php echo esc_html($ettn ?: '—'); ?></code></p>
                <p>
                    <a class="button" href="<?php echo esc_url(self::build_download_url($invoice_id, 'pdf')); ?>">
                        <?php esc_html_e('PDF indir', 'finansfatura-for-woocommerce'); ?>
                    </a>
                    <a class="button" href="<?php echo esc_url(self::build_download_url($invoice_id, 'html')); ?>">
                        <?php esc_html_e('HTML', 'finansfatura-for-woocommerce'); ?>
                    </a>
                </p>
            <?php else: ?>
                <p><?php esc_html_e('Bu sipariş için henüz fatura kesilmedi.', 'finansfatura-for-woocommerce'); ?></p>
            <?php endif; ?>
            <?php if ($last_error !== ''): ?>
                <p class="ff-error"><strong><?php esc_html_e('Son hata', 'finansfatura-for-woocommerce'); ?>:</strong> <?php echo esc_html($last_error); ?></p>
            <?php endif; ?>
            <p>
                <?php if ($txn === ''): ?>
                    <button type="button" class="button" data-ff-action="ff_sync_sale">
                        <?php esc_html_e('Satışı aktar', 'finansfatura-for-woocommerce'); ?>
                    </button>
                <?php endif; ?>
                <button type="button" class="button button-primary" data-ff-action="ff_manual_issue">
                    <?php esc_html_e('Fatura Kes', 'finansfatura-for-woocommerce'); ?>
                </button>
                <button type="button" class="button" data-ff-action="ff_refresh_status">
                    <?php esc_html_e('Durumu yenile', 'finansfatura-for-woocommerce'); ?>
                </button>
            </p>
            <span class="ff-result"></span>
        </div>
        <?php
    }

    /** Builds a nonced admin-post URL that proxies the download server-side. */
    private static function build_download_url(string $invoice_id, string $format): string
    {
        return add_query_arg(
            [
                'action'     => 'ff_download_invoice',
                'invoice_id' => $invoice_id,
                'format'     => $format,
                '_wpnonce'   => wp_create_nonce('ff_download_' . $invoice_id),
            ],
            admin_url('admin-post.php')
        );
    }

    /**
     * Streams the rendered invoice through the WP admin. The credential never
     * leaves the server; the browser only sees the bytes.
     */
    public static function admin_post_download(): void
    {
        if (!current_user_can('manage_woocommerce')) {
            wp_die(esc_html__('Yetkisiz erişim.', 'finansfatura-for-woocommerce'), '', ['response' => 403]);
        }
        $invoice_id = isset($_GET['invoice_id']) ? sanitize_text_field(wp_unslash($_GET['invoice_id'])) : '';
        $format     = isset($_GET['format']) ? sanitize_key(wp_unslash($_GET['format'])) : 'pdf';
        $types      = ['pdf' => 'application/pdf', 'html' => 'text/html', 'xml' => 'application/xml'];
        if ($invoice_id === '' || !isset($types[$format])) {
            wp_die(esc_html__('Geçersiz istek.', 'finansfatura-for-woocommerce'), '', ['response' => 400]);
        }
        if (!check_admin_referer('ff_download_' . $invoice_id)) {
            wp_die(esc_html__('Geçersiz nonce.', 'finansfatura-for-woocommerce'), '', ['response' => 403]);
        }

        $client = new FF_Api_Client();
        $body = $client->download($invoice_id, $format);
        if (is_wp_error($body)) {
            wp_die(esc_html($body->get_error_message()), '', ['response' => 502]);
        }

        nocache_headers();
        header('Content-Type: ' . $types[$format]);
        header('Content-Disposition: attachment; filename="' . $invoice_id . '.' . $format . '"');
        header('Content-Length: ' . strlen($body));
        echo $body; // phpcs:ignore WordPress.Security.EscapeOutput.OutputNotEscaped -- Binary invoice payload (PDF/XML/HTML download), escaping would corrupt it.
        exit;
    }

    /** "Fatura Kes" — creates the missing sale first, then issues. */
    public static function ajax_manual_issue(): void
    {
        $order = self::ajax_order();
        $resp = self::issue_invoice($order);
        if (is_wp_error($resp)) {
            wp_send_json_error(['message' => $resp->get_error_message()]);
        }
        wp_send_json_success([
            'invoice_id' => FF_Order_Meta::get($order, FF_Order_Meta::INVOICE_ID),
            'ettn'       => FF_Order_Meta::get($order, FF_Order_Meta::ETTN),
            'status'     => FF_Order_Meta::get($order, FF_Order_Meta::STATUS),
        ]);
    }

    /** "Satışı aktar" — step 1 alone, for stores that invoice from the panel. */
    public static function ajax_sync_sale(): void
    {
        $order = self::ajax_order();
        $txn = self::ensure_sale($order);
        if (is_wp_error($txn)) {
            wp_send_json_error(['message' => $txn->get_error_message()]);
        }
        wp_send_json_success(['transaction_id' => $txn]);
    }

    public static function ajax_refresh_status(): void
    {
        $order = self::ajax_order();
        $row = self::refresh_status($order);
        if (is_wp_error($row)) {
            wp_send_json_error(['message' => $row->get_error_message()]);
        }
        wp_send_json_success($row);
    }

    /** Shared guard for the three admin-ajax actions. */
    private static function ajax_order(): WC_Order
    {
        if (!current_user_can('manage_woocommerce') || !check_ajax_referer('ff_admin', 'nonce', false)) {
            wp_send_json_error(['message' => 'forbidden'], 403);
        }
        $order = wc_get_order(isset($_POST['order_id']) ? absint(wp_unslash($_POST['order_id'])) : 0);
        if (!$order instanceof WC_Order) {
            wp_send_json_error(['message' => 'order not found'], 404);
        }
        return $order;
    }
}
