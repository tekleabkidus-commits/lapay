<?php

declare(strict_types=1);

namespace App\Modules\Tenancy;

use App\Kernel\Tenancy\T;
use App\Modules\Files\Files;

final class Branding
{
    public const TEXTS = ['brand_name', 'short_name', 'login_title', 'login_subtitle', 'backoffice_display_name', 'agent_portal_display_name', 'support_telegram_link', 'support_phone', 'support_email'];

    public const COLORS = ['primary_color', 'secondary_color', 'accent_color', 'background_color', 'text_color'];

    public const PICTURES = ['primary_logo_ref', 'app_icon_ref', 'favicon_ref', 'login_background_ref'];

    /** @return array<string, ?string> */
    public static function wire(): array
    {
        $b = T::q('tenant_branding')->first();
        $out = [];
        foreach ([...self::TEXTS, ...self::COLORS] as $k) {
            $out[$k] = $b?->{$k};
        }
        foreach (self::PICTURES as $k) {
            $out[str_replace('_ref', '_url', $k)] = $b?->{$k} === null ? null : Files::publicUrl($b->{$k});
        }
        $out['brand_name'] ??= Settings::tenant()->name;

        return $out;
    }
}
