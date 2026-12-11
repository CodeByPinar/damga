<?php
declare(strict_types=1);

namespace Damga;

final class View
{
    public static function render(string $template, array $vars = [], string $layout = 'layout'): string
    {
        $content = self::partial($template, $vars);
        if ($layout === '') {
            return $content;
        }
        return self::partial($layout, $vars + ['content' => $content]);
    }

    public static function partial(string $template, array $vars = []): string
    {
        $file = DAMGA_ROOT . '/templates/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("Şablon yok: $template");
        }
        extract($vars, EXTR_SKIP);
        ob_start();
        try {
            require $file;
        } catch (\Throwable $e) {
            ob_end_clean();
            throw $e;
        }
        return (string) ob_get_clean();
    }
}
