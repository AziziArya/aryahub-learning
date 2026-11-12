<?php
declare(strict_types=1);

namespace AryaHub\View;

/**
 * Server-side HTML rendering with escape-by-default discipline.
 * Templates receive `$e` (escape) and `$v` (data). The rule: every value goes through `$e(...)`. The only unescaped
 * output is `$content` in a layout, which is the already-rendered inner template.
 */
final class View
{
    public function __construct(private readonly string $dir) {}

    public static function e(mixed $value): string
    {
        return htmlspecialchars((string) $value, ENT_QUOTES | ENT_SUBSTITUTE | ENT_HTML5, 'UTF-8');
    }

    /** @param array<string, mixed> $data */
    public function render(string $template, array $data = [], ?string $layout = 'layout'): string
    {
        $html = $this->include($template, $data);
        return $layout === null ? $html : $this->include($layout, $data + ['content' => $html]);
    }

    /** @param array<string, mixed> $data */
    private function include(string $template, array $data): string
    {
        if (!preg_match('#^[a-z0-9_]+(/[a-z0-9_]+)*$#', $template)) {   // blocks ../ traversal and odd characters
            throw new \InvalidArgumentException('Invalid template name.');
        }
        $file = $this->dir . '/' . $template . '.php';
        if (!is_file($file)) {
            throw new \RuntimeException("Template '$template' not found.");
        }
        $render = static function (string $__file, array $v): string {
            $e = static fn(mixed $x): string => View::e($x);
            $content = $v['content'] ?? '';
            ob_start();
            try {
                require $__file;
                return (string) ob_get_contents();
            } finally {
                ob_end_clean();
            }
        };
        return $render($file, $data);
    }
}
