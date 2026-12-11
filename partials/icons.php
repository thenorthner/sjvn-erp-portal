<?php
/* icon('users') inlines assets/icons/ui-users.svg (Lucide, local file) as a decorative glyph.
   logo_img('sap') prints a real brand logo <img> from assets/icons/<name>.svg in its own colours. */
if (!function_exists('icon')) {
    function icon(string $name, string $class = ''): string {
        static $cache = [];
        if (!isset($cache[$name])) {
            $file = __DIR__ . '/../assets/icons/ui-' . $name . '.svg';
            $svg  = is_file($file) ? file_get_contents($file) : '';
            $svg  = preg_replace('/\s(role|aria-label)="[^"]*"/', '', $svg);
            $svg  = preg_replace('/\sclass="[^"]*"/', '', $svg, 1);
            $cache[$name] = $svg;
        }
        $cls = trim('ic ' . $class);
        return preg_replace('/^<svg/', '<svg class="' . $cls . '" aria-hidden="true" focusable="false"', $cache[$name], 1);
    }
    function logo_img(string $name, string $alt = '', int $size = 24): string {
        return '<img class="ic-logo" src="assets/icons/' . $name . '.svg" alt="' . htmlspecialchars($alt) . '" width="' . $size . '" height="' . $size . '">';
    }
}
