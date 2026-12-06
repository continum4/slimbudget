<?php
declare(strict_types=1);

namespace App\Services;

/**
 * The icons a group can show beside its name: line drawings on a 24×24 grid, one SVG path each.
 * Decorative only, so the markup hides them from screen readers; the name next to them is what is read.
 */
final class Icons
{
    public const PATHS = [
        'house' => 'M3 10.5 12 3l9 7.5V20a1 1 0 0 1-1 1h-5v-6H9v6H4a1 1 0 0 1-1-1z',
        'cart' => 'M2 3h3l2.7 12.2a1 1 0 0 0 1 .8h9.6a1 1 0 0 0 1-.8L21 7H6M7.5 20a1.5 1.5 0 1 0 3 0a1.5 1.5 0 1 0-3 0M16.5 20a1.5 1.5 0 1 0 3 0a1.5 1.5 0 1 0-3 0',
        'utensils' => 'M7 2v20M4 2v6a3 3 0 0 0 6 0V2M17 22V2c-2.2 0-4 2.7-4 6s1.8 5 4 5',
        'card' => 'M4 5h16a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H4a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2zM2 10h20M6 15h4',
        'bolt' => 'M13 2 4 14h7l-1 8 9-12h-7z',
        'car' => 'M3 17v-4l2-5a2 2 0 0 1 1.9-1.4h10.2A2 2 0 0 1 19 8l2 5v4M3 13h18M5.5 17a2 2 0 1 0 4 0a2 2 0 1 0-4 0M14.5 17a2 2 0 1 0 4 0a2 2 0 1 0-4 0',
        'health' => 'M20.8 8.6a5 5 0 0 0-8.8-3.2A5 5 0 0 0 3.2 8.6C3.2 14 12 20 12 20s8.8-6 8.8-11.4zM7 12h3l1.5-2.5 2 5L15 12h2',
        'screen' => 'M5 5h14a2 2 0 0 1 2 2v10a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2V7a2 2 0 0 1 2-2zM10 9l5 3-5 3z',
        'shirt' => 'M8 3 3 6l2 4 2-1v12h10V9l2 1 2-4-5-3a4 4 0 0 1-8 0z',
        'hanger' => 'M10 5a2 2 0 1 1 2 2v2l8.4 6.7a1 1 0 0 1-.6 1.8H4.2a1 1 0 0 1-.6-1.8L12 9',
        'mirror' => 'M12 2a6 6.5 0 1 0 0 13a6 6.5 0 1 0 0-13zM12 4.5a3.8 4.2 0 1 0 0 8.4a3.8 4.2 0 1 0 0-8.4zM11 15v6.5h2V15',
        'lipstick' => 'M8 13h8v8H8zM9.5 13V9h5v4M10.5 9V4.5l3-1.5v6',
        'ticket' => 'M3 7h18v3a2 2 0 0 0 0 4v3H3v-3a2 2 0 0 0 0-4zM14 7v2M14 11v2M14 15v2',
        'bank' => 'M3 10 12 4l9 6M5 10v8M9.7 10v8M14.3 10v8M19 10v8M3 20h18',
        'gift' => 'M3 8h18v4H3zM5 12v9h14v-9M12 8v13M12 8c-1.5-3-5-3.5-5-1.5S10 8 12 8zM12 8c1.5-3 5-3.5 5-1.5S14 8 12 8z',
        'plane' => 'M21 3 3 10.5l7 2.5 2.5 7zM10 13l5-5',
        'phone' => 'M7 2h10a1 1 0 0 1 1 1v18a1 1 0 0 1-1 1H7a1 1 0 0 1-1-1V3a1 1 0 0 1 1-1zM11 18h2',
        'dumbbell' => 'M6 7v10M3 9v6M18 7v10M21 9v6M6 12h12',
        'book' => 'M4 4h6a3 3 0 0 1 3 3v13a2 2 0 0 0-2-2H4zM20 4h-6a3 3 0 0 0-3 3v13a2 2 0 0 1 2-2h7z',
        'school' => 'M2 9l10-5 10 5-10 5zM6 11v5c0 1.7 2.7 3 6 3s6-1.3 6-3v-5M22 9v6',
        'briefcase' => 'M3 7h18v13H3zM8 7V4h8v3M3 13h18',
        'shield' => 'M12 2 4 5v6c0 5 3.4 9.3 8 11 4.6-1.7 8-6 8-11V5z',
        'dots' => 'M5 12a1.5 1.5 0 1 0 3 0a1.5 1.5 0 1 0-3 0M10.5 12a1.5 1.5 0 1 0 3 0a1.5 1.5 0 1 0-3 0M16 12a1.5 1.5 0 1 0 3 0a1.5 1.5 0 1 0-3 0',
    ];

    /** The icon's markup, or '' for none or an unknown key. $class sizes it: '' or 'small'. */
    public static function html(?string $key, string $class = ''): string
    {
        $path = self::PATHS[$key ?? ''] ?? null;
        if ($path === null) {
            return '';
        }
        return '<span class="icon' . ($class !== '' ? ' ' . htmlspecialchars($class) : '') . '" aria-hidden="true">'
            . '<svg viewBox="0 0 24 24" focusable="false"><path d="' . $path . '"/></svg></span>';
    }
}
