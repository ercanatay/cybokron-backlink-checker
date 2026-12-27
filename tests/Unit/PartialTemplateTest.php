<?php

declare(strict_types=1);

use BacklinkChecker\I18n\Translator;
use BacklinkChecker\Support\ViewFormatter;
use BacklinkChecker\Support\ViewRenderer;
use BacklinkChecker\Tests\TestRunner;

return static function (TestRunner $t): void {
    $root = dirname(__DIR__, 2);
    $views = new ViewRenderer($root . '/templates');
    $translator = new Translator($root . '/resources/lang', ['en-US', 'ar-SA'], 'en-US');

    $partial = static function (string $name, array $data = [], string $locale = 'en-US') use (&$partial, $views, $translator): string {
        return $views->render('partials/' . $name, $data + [
            't' => static fn (string $key, array $params = []): string => $translator->trans($key, $params, $locale),
            'e' => ViewFormatter::escape(...),
            'partial' => static fn (string $child, array $params = []): string => $partial($child, $params, $locale),
            'csrfToken' => 'tok"en',
            'locale' => $locale,
            'isRtl' => $translator->isRtl($locale),
        ]);
    };

    $t->test('page head links the versioned stylesheets', static function () use ($t, $partial, $root): void {
        $head = $partial('head', ['title' => '<x>']);
        $t->assertTrue(str_starts_with($head, '<!doctype html>'), 'nothing before the doctype');
        $t->assertTrue(str_contains($head, '<title>&lt;x&gt; - Cybokron Backlink Checker</title>'));
        $t->assertTrue(str_contains($head, '<meta name="color-scheme" content="light dark">'));
        foreach (['bc.css', 'fonts.css'] as $file) {
            $t->assertTrue(str_contains($head, '/assets/' . $file . '?v=' . filemtime($root . '/public/assets/' . $file) . '"'), $file);
        }
        $t->assertTrue(str_contains($partial('head', [], 'ar-SA'), '<html lang="ar-SA" dir="rtl">'));
    });

    $t->test('every font in the stylesheet is served locally', static function () use ($t, $root): void {
        $css = (string) file_get_contents($root . '/public/assets/fonts.css');
        preg_match_all('/url\(([^)]+)\)/', $css, $matches);
        $t->assertNotEmpty($matches[1]);
        foreach (array_unique($matches[1]) as $url) {
            $t->assertTrue(is_file($root . '/public/assets/' . $url), $url);
        }
    });

    $t->test('top bar has the dashboard link and the logout form', static function () use ($t, $partial): void {
        $bar = $partial('topbar');
        $t->assertTrue(str_contains($bar, '<form method="post" action="/logout" class="logout">'));
        $t->assertTrue(str_contains($bar, 'name="_csrf" value="tok&quot;en"'));
        $t->assertTrue(str_contains($bar, '<span class="long">Cybokron </span>Backlink Checker'));
        $t->assertTrue(!str_contains($bar, 'aria-current'));
        $t->assertTrue(str_contains($partial('topbar', ['onDashboard' => true]), 'href="/dashboard" aria-current="page"'));
    });

    $t->test('breadcrumb marks the last item as current', static function () use ($t, $partial): void {
        $crumbs = $partial('crumbs', ['items' => [['label' => 'A & B', 'href' => '/projects/1'], ['label' => '#5']]]);
        $t->assertTrue(str_contains($crumbs, '<a href="/projects/1"><bdi>A &amp; B</bdi></a>'));
        $t->assertTrue(str_contains($crumbs, '<span aria-current="page"><bdi>#5</bdi></span>'));
        $t->assertSame(1, substr_count($crumbs, 'aria-current'));
    });

    $t->test('message box role follows its type', static function () use ($t, $partial): void {
        $error = $partial('flash', ['type' => 'error', 'message' => '<b>', 'detail' => 'HTTP 500', 'technical' => true]);
        $t->assertTrue(str_contains($error, '<div class="flash error" role="alert">'));
        $t->assertTrue(str_contains($error, '<p>&lt;b&gt;</p><p class="mono break" dir="ltr">HTTP 500</p>'));
        $t->assertTrue(str_contains($partial('flash', ['type' => 'success', 'message' => 'x']), '<div class="flash success" role="status">'));
        $t->assertTrue(str_contains($partial('flash', ['type' => '"x', 'message' => 'x']), '<div class="flash info"'), 'unknown type');
    });

    $t->test('confirmation dialog submits the form on the page', static function () use ($t, $partial): void {
        $dialog = $partial('confirm_dialog', [
            'id' => 'cancel', 'formId' => 'cancel-form', 'heading' => 'H?', 'body' => '<i>', 'keepLabel' => 'Keep', 'confirmLabel' => 'Go', 'danger' => true,
        ]);
        $t->assertTrue(str_contains($dialog, '<dialog class="dialog" id="cancel" aria-labelledby="cancel-title">'));
        $t->assertTrue(str_contains($dialog, '<button type="submit" form="cancel-form" class="btn danger solid">'));
        $t->assertTrue(str_contains($dialog, '&lt;i&gt;'));
        $t->assertTrue(!str_contains($dialog, '<form'), 'no second form');
    });

    $t->test('failing template leaves no partial output', static function () use ($t): void {
        $dir = sys_get_temp_dir() . '/backlink_checker_view_' . uniqid('', true);
        mkdir($dir);
        file_put_contents($dir . '/broken.php', '<?php echo "half"; throw new LogicException("x");');
        $level = ob_get_level();
        ob_start();
        try {
            (new ViewRenderer($dir))->render('broken');
            $thrown = false;
        } catch (LogicException) {
            $thrown = true;
        } finally {
            $output = ob_get_clean();
            unlink($dir . '/broken.php');
            rmdir($dir);
        }
        $t->assertTrue($thrown);
        $t->assertSame('', $output);
        $t->assertSame($level, ob_get_level());
    });
};
