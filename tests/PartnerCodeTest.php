<?php
namespace Finansfatura\Woo\Tests;

use PHPUnit\Framework\TestCase;

require_once __DIR__ . '/../includes/class-ff-partner-code.php';

/** "Kurulumu yapan iş ortağı kodu": biçim, metinler ve Finansfatura çağrısı. */
final class PartnerCodeTest extends TestCase
{
    public function test_normalize_and_shape(): void
    {
        $this->assertSame('VORTIQ', \FF_Partner_Code::normalize(' vor-tiq '));
        $this->assertSame(16, strlen(\FF_Partner_Code::normalize(str_repeat('a', 20))));
        $this->assertTrue(\FF_Partner_Code::is_shape('X7K2M9QP'));
        $this->assertFalse(\FF_Partner_Code::is_shape('ABC'));
        $this->assertFalse(\FF_Partner_Code::is_shape('ab12'));
    }

    public function test_error_texts(): void
    {
        $this->assertStringContainsString('ücretli paket', \FF_Partner_Code::error_text('ERROR_PARTNER_CODE_AFTER_PAID_LICENSE'));
        $this->assertStringContainsString('tekrar deneyin', \FF_Partner_Code::error_text('BILINMEYEN'));
        $this->assertStringContainsString('30 gün', \FF_Partner_Code::blocked_text('WINDOW_CLOSED'));
    }

    public function test_call_posts_to_integrations_with_auth_and_reads_data(): void
    {
        $seen = [];
        $transport = function (string $method, string $url, array $headers, ?string $body) use (&$seen) {
            $seen = compact('method', 'url', 'headers', 'body');
            return ['status' => 200, 'body' => '{"data":{"partner":{"name":"Vortiq"},"can_enter_code":false}}'];
        };
        $res = \FF_Partner_Code::call('POST', '/partner', ['code' => 'VORTIQ', 'provider' => 'WOOCOMMERCE'], $transport, ['X-Api-Key' => 'k'], 'https://api.example/');
        $this->assertTrue($res['ok']);
        $this->assertSame('Vortiq', $res['data']['partner']['name']);
        $this->assertSame('https://api.example/v1/integrations/partner', $seen['url']);
        $this->assertSame('k', $seen['headers']['X-Api-Key']);
        $this->assertSame(['code' => 'VORTIQ', 'provider' => 'WOOCOMMERCE'], json_decode($seen['body'], true));
    }

    public function test_call_surfaces_upstream_reason(): void
    {
        $transport = fn() => ['status' => 400, 'body' => '{"message":"ERROR_PARTNER_CODE_WINDOW_CLOSED","status_code":400}'];
        $res = \FF_Partner_Code::call('POST', '/partner', ['code' => 'X'], $transport, ['X-Api-Key' => 'k'], 'https://api.example');
        $this->assertFalse($res['ok']);
        $this->assertSame('ERROR_PARTNER_CODE_WINDOW_CLOSED', $res['message']);
    }

    public function test_call_transport_failure_is_not_fatal(): void
    {
        $transport = function () { throw new \RuntimeException('down'); };
        $res = \FF_Partner_Code::call('GET', '/partner', null, $transport, ['X-Api-Key' => 'k'], 'https://api.example');
        $this->assertFalse($res['ok']);
        $this->assertSame(0, $res['status']);
    }

    public function test_disabled_by_default(): void
    {
        $this->assertFalse(\FF_Partner_Code::enabled());
    }
}
