<?php

namespace Finansfatura\Woo\Tests;

use PHPUnit\Framework\TestCase;
use FF_Api_Client;
use FF_Conflict;
use FF_Order_Hooks;
use FF_Order_Meta;
use WC_Order;
use WC_Order_Item_Product;
use WP_Error;

/**
 * 409 "isleniyor": ayni siparis o an baska bir istekte (ikinci kanca, cift
 * tik) isleniyor. Hata degil; "basarisiz" yazilmamali, deneme hakki
 * yanmamali ve bir dakika sonra yeniden sorulmali.
 */
class InProgressTest extends TestCase
{
    protected function setUp(): void
    {
        FF_Api_Client::reset();
        ff_test_reset();
    }

    private function order(): WC_Order
    {
        $item = new WC_Order_Item_Product();
        $item->id = 1;
        $item->name = 'Ürün';
        $item->quantity = 1;
        $item->subtotal = 100;
        $item->subtotal_tax = 20;
        $item->total = 100;
        $item->total_tax = 20;

        $order = new WC_Order();
        $order->id = 77;
        $order->total = 120.0;
        $order->items = [$item];
        FF_Order_Meta::set($order, FF_Order_Meta::RECIPIENT_TYPE, 'bireysel');
        FF_Order_Meta::set($order, FF_Order_Meta::TCKN, '12345678901');
        $GLOBALS['ff_orders'][77] = $order;
        return $order;
    }

    private static function inProgress(string $code = 'ERROR_IMPORT_IN_PROGRESS'): WP_Error
    {
        return new WP_Error('ff_api_error', FF_Conflict::message(), [
            'status' => 409, 'retryable' => true, 'in_progress' => true, 'body' => ['message' => $code],
        ]);
    }

    public function test_detects_only_the_two_in_progress_codes_on_409(): void
    {
        self::assertTrue(FF_Conflict::is_in_progress(409, ['message' => 'ERROR_IMPORT_IN_PROGRESS', 'status_code' => 409]));
        self::assertTrue(FF_Conflict::is_in_progress(409, ['code' => 'ERROR_ISSUANCE_IN_PROGRESS']));
        self::assertFalse(FF_Conflict::is_in_progress(409, ['message' => 'ERROR_ALREADY_INVOICED']));
        self::assertFalse(FF_Conflict::is_in_progress(500, ['message' => 'ERROR_IMPORT_IN_PROGRESS']));
        self::assertFalse(FF_Conflict::is_in_progress(409, null));
    }

    public function test_sale_in_progress_is_not_an_error_and_is_retried_in_a_minute(): void
    {
        FF_Api_Client::$responses = ['create_sale' => [self::inProgress()]];
        $order = $this->order();

        FF_Order_Hooks::on_paid(77);

        self::assertSame('', FF_Order_Meta::get($order, FF_Order_Meta::LAST_ERROR));
        self::assertSame('0', FF_Order_Meta::get($order, FF_Order_Meta::RETRY_COUNT, '0'));
        self::assertSame([FF_Conflict::message()], $order->notes);
        self::assertCount(1, $GLOBALS['ff_scheduled']);
        self::assertSame(FF_Order_Hooks::RETRY_SALE_HOOK, $GLOBALS['ff_scheduled'][0]['hook']);
        self::assertSame([77], $GLOBALS['ff_scheduled'][0]['args']);
        self::assertLessThanOrEqual(time() + 60, $GLOBALS['ff_scheduled'][0]['ts']);
    }

    public function test_sale_retry_fills_the_transaction_id_from_the_winner(): void
    {
        FF_Api_Client::$responses = ['create_sale' => [
            self::inProgress(),
            ['transaction_id' => 'txn-1', 'already_imported' => true],
        ]];
        $order = $this->order();

        FF_Order_Hooks::on_paid(77);
        FF_Order_Hooks::on_retry_sale(77);

        self::assertSame('txn-1', FF_Order_Meta::get($order, FF_Order_Meta::TRANSACTION_ID));
        self::assertSame('0', FF_Order_Meta::get($order, FF_Order_Meta::WAIT_COUNT));
        // Kazanan zaten not dustu; "zaten aktarildi" ikinci not yazmaz.
        self::assertSame([FF_Conflict::message()], $order->notes);
    }

    public function test_repeated_in_progress_notes_once_and_does_not_double_schedule(): void
    {
        FF_Api_Client::$responses = ['create_sale' => [self::inProgress(), self::inProgress()]];
        $order = $this->order();

        FF_Order_Hooks::on_paid(77);
        FF_Order_Hooks::on_paid(77);

        self::assertCount(1, $order->notes);
        self::assertCount(1, $GLOBALS['ff_scheduled']);
        self::assertSame('2', FF_Order_Meta::get($order, FF_Order_Meta::WAIT_COUNT));
    }

    public function test_gives_up_to_the_merchant_after_the_wait_limit(): void
    {
        $order = $this->order();
        FF_Order_Meta::set($order, FF_Order_Meta::WAIT_COUNT, (string) FF_Order_Hooks::MAX_IN_PROGRESS_WAITS);
        FF_Api_Client::$responses = ['create_sale' => [self::inProgress()]];

        FF_Order_Hooks::on_paid(77);

        self::assertNotSame('', FF_Order_Meta::get($order, FF_Order_Meta::LAST_ERROR));
        self::assertSame([], $GLOBALS['ff_scheduled']);
    }

    public function test_invoice_in_progress_keeps_the_retry_budget(): void
    {
        FF_Api_Client::$responses = [
            'create_sale' => [['transaction_id' => 'txn-1']],
            'issue'       => [self::inProgress('ERROR_ISSUANCE_IN_PROGRESS')],
        ];
        $order = $this->order();

        FF_Order_Hooks::issue_invoice($order, null);

        self::assertSame('', FF_Order_Meta::get($order, FF_Order_Meta::LAST_ERROR));
        self::assertSame('0', FF_Order_Meta::get($order, FF_Order_Meta::RETRY_COUNT, '0'));
        self::assertSame(FF_Order_Hooks::RETRY_HOOK, $GLOBALS['ff_scheduled'][0]['hook']);
        self::assertSame([77, 0], $GLOBALS['ff_scheduled'][0]['args']);
    }

    public function test_invoice_retry_skips_when_an_invoice_already_landed(): void
    {
        $order = $this->order();
        FF_Order_Meta::set($order, FF_Order_Meta::TRANSACTION_ID, 'txn-1');
        FF_Order_Meta::set($order, FF_Order_Meta::INVOICE_ID, 'inv-1');

        FF_Order_Hooks::on_retry(77, 0);

        self::assertSame([], FF_Api_Client::$calls);
    }

    public function test_a_real_sale_failure_is_still_reported_and_retried_on_backoff(): void
    {
        FF_Api_Client::$responses = ['create_sale' => [new WP_Error('ff_api_error', 'sunucu hatası', ['status' => 503, 'retryable' => true])]];
        $order = $this->order();

        FF_Order_Hooks::on_paid(77);

        self::assertSame('sunucu hatası', FF_Order_Meta::get($order, FF_Order_Meta::LAST_ERROR));
        self::assertSame('1', FF_Order_Meta::get($order, FF_Order_Meta::RETRY_COUNT));
        self::assertSame(FF_Order_Hooks::RETRY_SALE_HOOK, $GLOBALS['ff_scheduled'][0]['hook']);
    }
}
