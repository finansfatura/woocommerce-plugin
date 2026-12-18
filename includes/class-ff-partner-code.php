<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * "Kurulumu yapan iş ortağı kodu" (Partner programı §3.4).
 *
 * Eklentiyi bir ajans/iş ortağı kurduysa kendi kodunu ayarlar ekranına girer;
 * mükellef hesabı o ortağa bağlanır. Kod bir kez girilir. Kurallar (partnersiz
 * hesap, ilk ücretli paketten önce, açılıştan en çok 30 gün) Finansfatura'da
 * uygulanır; burası yalnız sonucunu anlatır.
 *
 * Uçlar integration-service'te (eklentinin kendi kimliğiyle — API anahtarı ya
 * da OAuth jetonu):
 *   GET  /v1/integrations/partner              → durum
 *   GET  /v1/integrations/partner-codes/{kod}  → {valid, code, partner_name}
 *   POST /v1/integrations/partner {code, provider}
 *
 * Bayrak: varsayılan KAPALI. wp-config.php'de
 *   define('FF_PARTNER_CODE_ENABLED', true);
 * ya da `ff_partner_code_enabled` filtresi. Açık ama uç kapalıysa (404) bölüm
 * kendiliğinden gizlenir.
 */
class FF_Partner_Code
{
    public const AJAX_STATUS = 'ff_partner_code_status';
    public const AJAX_LOOKUP = 'ff_partner_code_lookup';
    public const AJAX_ATTACH = 'ff_partner_code_attach';
    private const NONCE = 'ff_partner_code';

    /** Kod girilemeyiş sebebi → metin. */
    public const BLOCKED = [
        'ALREADY_ATTACHED' => 'Bu hesap zaten bir iş ortağına bağlı; kod değiştirilemez.',
        'PAID_LICENSE'     => 'Hesapta ücretli paket alınmış; iş ortağı kodu yalnız ilk ücretli paketten önce girilebilir.',
        'WINDOW_CLOSED'    => 'İş ortağı kodu hesap açılışından sonraki 30 gün içinde girilebilir; bu süre doldu.',
        'USER_TYPE'        => 'İş ortağı kodunu yalnız hesap sahibi girebilir.',
    ];

    /** Finansfatura hata kodu → metin. */
    public const ERRORS = [
        'ERROR_PARTNER_CODE_REQUIRED'               => 'İş ortağı kodunu yazın.',
        'ERROR_PARTNER_CODE_FORMAT'                 => 'Kod 4–16 harf ve rakamdan oluşur.',
        'ERROR_PARTNER_CODE_INVALID'                => 'Bu kodla eşleşen bir iş ortağı yok.',
        'ERROR_COMPANY_ALREADY_ATTACHED_TO_PARTNER' => 'Bu hesap zaten bir iş ortağına bağlı; kod değiştirilemez.',
        'ERROR_PARTNER_CODE_AFTER_PAID_LICENSE'     => 'Hesapta ücretli paket alınmış; iş ortağı kodu yalnız ilk ücretli paketten önce girilebilir.',
        'ERROR_PARTNER_CODE_WINDOW_CLOSED'          => 'İş ortağı kodu hesap açılışından sonraki 30 gün içinde girilebilir; bu süre doldu.',
        'ERROR_PARTNER_SELF_ATTRIBUTION'            => 'İş ortağı kendi hesabını kendine bağlayamaz.',
    ];

    public static function boot(): void
    {
        if (!self::enabled()) {
            return;
        }
        add_action('wp_ajax_' . self::AJAX_STATUS, [__CLASS__, 'ajax_status']);
        add_action('wp_ajax_' . self::AJAX_LOOKUP, [__CLASS__, 'ajax_lookup']);
        add_action('wp_ajax_' . self::AJAX_ATTACH, [__CLASS__, 'ajax_attach']);
    }

    public static function enabled(): bool
    {
        $default = defined('FF_PARTNER_CODE_ENABLED') && FF_PARTNER_CODE_ENABLED;
        return (bool) (function_exists('apply_filters') ? apply_filters('ff_partner_code_enabled', $default) : $default);
    }

    /** user-service ile aynı biçim: büyük harf, A-Z0-9, en çok 16. */
    public static function normalize(string $raw): string
    {
        return substr((string) preg_replace('/[^A-Z0-9]/', '', strtoupper($raw)), 0, 16);
    }

    public static function is_shape(string $code): bool
    {
        return (bool) preg_match('/^[A-Z0-9]{4,16}$/', $code);
    }

    public static function error_text(?string $code): string
    {
        return self::ERRORS[$code ?? ''] ?? 'Kod şu anda kaydedilemedi, birazdan tekrar deneyin.';
    }

    public static function blocked_text(?string $reason): string
    {
        return self::BLOCKED[$reason ?? ''] ?? 'İş ortağı kodu bu hesapta girilemiyor.';
    }

    /**
     * Finansfatura çağrısı. Taşıyıcı ve kimlik testte verilir; WordPress'te
     * eklentinin kendi ayarlarından (FF_Api_Client ile aynı yol).
     *
     * @param array<string,string>|null $auth  ['X-Api-Key' => ...] ya da ['Authorization' => 'Bearer ...']
     * @return array{ok:bool,status:int,data:?array,message:?string}
     */
    public static function call(string $method, string $path, ?array $body = null, ?callable $transport = null, ?array $auth = null, ?string $base = null): array
    {
        try {
            $auth      = $auth ?? self::auth();
            $transport = $transport ?? FF_Api_Client::transport();
            $base      = rtrim($base ?? FF_Settings::get('base_url', \Finansfatura\Client::DEFAULT_BASE_URL), '/');
            $res       = $transport($method, $base . '/v1/integrations' . $path, $auth + ['Content-Type' => 'application/json'], $body === null ? null : (string) json_encode($body));
        } catch (\Throwable $e) {
            return ['ok' => false, 'status' => 0, 'data' => null, 'message' => null];
        }
        $parsed = json_decode($res['body'], true);
        $ok     = $res['status'] >= 200 && $res['status'] < 300 && is_array($parsed['data'] ?? null);
        return [
            'ok'      => $ok,
            'status'  => (int) $res['status'],
            'data'    => $ok ? $parsed['data'] : null,
            'message' => is_array($parsed) && is_string($parsed['message'] ?? null) ? $parsed['message'] : null,
        ];
    }

    /** @return array<string,string> */
    private static function auth(): array
    {
        if (FF_Settings::get('auth_mode', 'api_key') === 'oauth') {
            return ['Authorization' => 'Bearer ' . FF_OAuth::access_token()];
        }
        $key = trim(FF_Settings::get('api_key'));
        if ($key === '') {
            throw new \RuntimeException('no api key');
        }
        return ['X-Api-Key' => $key];
    }

    private static function guard(): void
    {
        if (!current_user_can('manage_woocommerce') || !check_ajax_referer(self::NONCE, '_wpnonce', false)) {
            wp_send_json_error(['message' => 'forbidden'], 403);
        }
    }

    public static function ajax_status(): void
    {
        self::guard();
        $res = self::call('GET', '/partner');
        // Okunamazsa bölüm gizlenir: bilmediğimiz durumu göstermek yanlış yönlendirir.
        wp_send_json_success(['status' => $res['ok'] ? $res['data'] : null]);
    }

    public static function ajax_lookup(): void
    {
        self::guard();
        $code = self::normalize(sanitize_text_field(wp_unslash($_POST['code'] ?? '')));
        if (!self::is_shape($code)) {
            wp_send_json_success(['lookup' => ['valid' => false, 'code' => $code]]);
        }
        $res = self::call('GET', '/partner-codes/' . rawurlencode($code));
        wp_send_json_success(['lookup' => $res['ok'] ? $res['data'] : null]);
    }

    public static function ajax_attach(): void
    {
        self::guard();
        $code = self::normalize(sanitize_text_field(wp_unslash($_POST['code'] ?? '')));
        $res  = self::call('POST', '/partner', ['code' => $code, 'provider' => FF_Invoice_Mapper::PROVIDER]);
        if (!$res['ok']) {
            wp_send_json_error(['message' => self::error_text($res['message'])], 200);
        }
        wp_send_json_success(['status' => $res['data']]);
    }

    /** Ayarlar sayfasındaki bölüm; durum AJAX ile yüklenir, okunamazsa gizli kalır. */
    public static function render(): void
    {
        if (!self::enabled()) {
            return;
        }
        $t = fn(string $s) => esc_js(__($s, 'finansfatura-for-woocommerce'));
        ?>
        <div id="ff-partner-code" style="display:none">
            <h2><?php esc_html_e('Kurulumu yapan iş ortağı', 'finansfatura-for-woocommerce'); ?></h2>
            <p class="description"><?php esc_html_e('Eklentiyi bir ajans ya da iş ortağı kurduysa onun kodunu girin. İsteğe bağlıdır.', 'finansfatura-for-woocommerce'); ?></p>
            <div id="ff-partner-attached" style="display:none" class="notice notice-success inline"><p></p></div>
            <p id="ff-partner-blocked" style="display:none" class="description"></p>
            <table id="ff-partner-form" class="form-table" role="presentation" style="display:none">
                <tr>
                    <th scope="row"><label for="ff-partner-input"><?php esc_html_e('İş ortağı kodu', 'finansfatura-for-woocommerce'); ?></label></th>
                    <td>
                        <input id="ff-partner-input" type="text" class="regular-text code" autocomplete="off" spellcheck="false" placeholder="X7K2M9QP" maxlength="24" />
                        <p id="ff-partner-hint" class="description"></p>
                        <div class="notice notice-warning inline"><p><?php esc_html_e('Kod yalnız bir kez girilir; kaydettikten sonra değiştirilemez. Hesap açılışından sonraki 30 gün içinde ve ilk ücretli paketten önce girilebilir.', 'finansfatura-for-woocommerce'); ?></p></div>
                        <p><button type="button" id="ff-partner-save" class="button button-primary" disabled><?php esc_html_e('Kodu kaydet', 'finansfatura-for-woocommerce'); ?></button>
                        <span id="ff-partner-error" style="color:#b32d2e;margin-left:8px"></span></p>
                    </td>
                </tr>
            </table>
        </div>
        <script>
        (function(){
            var nonce = '<?php echo esc_js(wp_create_nonce(self::NONCE)); ?>';
            var BLOCKED = <?php echo wp_json_encode(array_map(fn($s) => __($s, 'finansfatura-for-woocommerce'), self::BLOCKED)); ?>;
            var $ = function(id){ return document.getElementById(id); };
            function post(action, data){
                var f = new FormData(); f.append('action', action); f.append('_wpnonce', nonce);
                Object.keys(data || {}).forEach(function(k){ f.append(k, data[k]); });
                return fetch(ajaxurl, { method: 'POST', body: f, credentials: 'same-origin' }).then(function(r){ return r.json(); });
            }
            function show(st){
                if (!st) return;
                $('ff-partner-code').style.display = '';
                $('ff-partner-form').style.display = 'none';
                $('ff-partner-blocked').style.display = 'none';
                if (st.partner) {
                    var p = $('ff-partner-attached').querySelector('p');
                    p.textContent = '<?php echo $t('Bu hesap şu iş ortağına bağlı:'); ?> ' + st.partner.name;
                    $('ff-partner-attached').style.display = '';
                } else if (!st.can_enter_code) {
                    $('ff-partner-blocked').textContent = BLOCKED[st.code_blocked_reason] || '<?php echo $t('İş ortağı kodu bu hesapta girilemiyor.'); ?>';
                    $('ff-partner-blocked').style.display = '';
                } else {
                    $('ff-partner-form').style.display = '';
                }
            }
            post('<?php echo esc_js(self::AJAX_STATUS); ?>').then(function(j){ if (j.success) show(j.data.status); });

            var input = $('ff-partner-input'), hint = $('ff-partner-hint'), save = $('ff-partner-save'), timer, valid = '';
            input.addEventListener('input', function(){
                var code = input.value.toUpperCase().replace(/[^A-Z0-9]/g, '').slice(0, 16);
                if (input.value !== code) input.value = code;
                valid = ''; save.disabled = true; hint.style.color = ''; hint.textContent = '';
                clearTimeout(timer);
                if (code.length && !/^[A-Z0-9]{4,16}$/.test(code)) { hint.textContent = '<?php echo $t('Kod 4–16 harf ve rakamdan oluşur.'); ?>'; return; }
                if (!code) return;
                timer = setTimeout(function(){
                    post('<?php echo esc_js(self::AJAX_LOOKUP); ?>', { code: code }).then(function(j){
                        if (input.value !== code || !j.success || !j.data.lookup) return;
                        if (j.data.lookup.valid) {
                            valid = code; save.disabled = false;
                            hint.style.color = '#00a32a'; hint.textContent = '✓ ' + j.data.lookup.partner_name + ' <?php echo $t('iş ortağı'); ?>';
                        } else {
                            hint.style.color = '#b32d2e'; hint.textContent = '<?php echo $t('Bu kodla eşleşen bir iş ortağı yok.'); ?>';
                        }
                    });
                }, 400);
            });
            save.addEventListener('click', function(){
                if (!valid) return;
                save.disabled = true; $('ff-partner-error').textContent = '';
                post('<?php echo esc_js(self::AJAX_ATTACH); ?>', { code: valid }).then(function(j){
                    if (j.success) { show(j.data.status); return; }
                    $('ff-partner-error').textContent = (j.data && j.data.message) || '';
                    save.disabled = false;
                });
            });
        })();
        </script>
        <?php
    }
}
