<?php
if (!defined('ABSPATH')) {
    exit;
}

/**
 * Finansfatura ayni siparisi (ya da belgesini) o an BASKA bir istekte
 * isliyor: 409 + bu kodlardan biri. Hata degil — kazanan istek satisi/belgeyi
 * olusturuyor; birazdan yeniden sorulunca "zaten aktarildi" (200) gelir.
 *
 * SDK 3.3 bunu ConflictException ile kendisi de soyluyor; govdeden okumak
 * paketlenen eski SDK'da da calissin diye.
 */
class FF_Conflict
{
    public const IN_PROGRESS_CODES = ['ERROR_IMPORT_IN_PROGRESS', 'ERROR_ISSUANCE_IN_PROGRESS'];

    /** @param mixed $body */
    public static function is_in_progress(int $status, $body): bool
    {
        if ($status !== 409 || !is_array($body)) {
            return false;
        }
        foreach (['message', 'code'] as $k) {
            if (isset($body[$k]) && in_array($body[$k], self::IN_PROGRESS_CODES, true)) {
                return true;
            }
        }
        return false;
    }

    public static function message(): string
    {
        return __('Finansfatura bu siparişi şu an işliyor; birkaç dakika içinde kendiliğinden tamamlanacak.', 'finansfatura-for-woocommerce');
    }
}
