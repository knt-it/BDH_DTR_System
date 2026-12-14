<?php
declare(strict_types=1);

namespace App\Core;

final class View
{
    public static function render(string $view, array $vars = [], bool $withLayout = true): void
    {
        extract($vars, EXTR_SKIP);
        ob_start();
        require APP_ROOT . '/views/' . $view . '.php';
        $content = ob_get_clean();
        if ($withLayout) {
            $flash = Http::takeFlash();
            $user = Auth::user();
            require APP_ROOT . '/views/layout.php';
        } else {
            echo $content;
        }
    }
}
