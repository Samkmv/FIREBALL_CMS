<?php

declare(strict_types=1);

namespace App\Services {
    final class UploadSettings
    {
        public static function maxFileSizeBytes(): int { return 10485760; }
    }
}

namespace {
    if (PHP_SAPI !== 'cli') {
        http_response_code(404);
        exit;
    }

    $root = dirname(__DIR__);
    define('WWW', $root . '/public');
    require_once $root . '/app/Models/FileManager.php';
    require_once $root . '/app/Services/UploadPolicy.php';
    require_once $root . '/app/Modules/BlockEditor/BlockEditorService.php';
    $translations = require $root . '/app/Languages/ru.php';

    function return_translation(string $key): string { return $GLOBALS['translations'][$key] ?? $key; }
    function apply_filters(string $hook, mixed $value, mixed ...$args): mixed { return $value; }
    function htmlSC(string $value): string { return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8'); }
    function get_user(): array { return ['id' => 17]; }
    function base_href(string $path): string { return $path; }
    function base_url(string $path): string { return 'file://' . WWW . $path; }
    function site_social_network_options(): array { return []; }

    $editor = new \App\Modules\BlockEditor\BlockEditorService();
    $types = [
        ['id' => 'intro', 'type' => 'text', 'data' => ['html' => '<a href="/cat">cat</a> <b>cat</b> <em>c</em>at']],
        ['id' => 'list', 'type' => 'bulletList', 'data' => ['items' => ['<strong>' . str_repeat('Длинный пункт ', 10) . '</strong>', 'Второй пункт']]],
        ['id' => 'gallery', 'type' => 'gallery', 'data' => ['items' => []]],
    ];
    $document = '<p>Fallback document</p><template data-fb-editor-state="2">'
        . base64_encode(json_encode(['version' => 2, 'blocks' => $types], JSON_THROW_ON_ERROR)) . '</template>';
    $scripts = array_filter($editor::scriptAssets(), static fn(string $url): bool => str_contains($url, '/editor2/'));
    ?>
<!doctype html>
<html lang="ru" data-bs-theme="light">
<head>
    <meta charset="utf-8">
    <meta name="viewport" content="width=device-width, initial-scale=1">
    <link rel="stylesheet" href="<?= htmlSC(base_url('/assets/default/css/theme.min.css')) ?>">
    <?php foreach ($editor::styleAssets() as $asset): ?><link rel="stylesheet" href="<?= htmlSC($asset) ?>"><?php endforeach; ?>
</head>
<body>
    <section class="fb-editor-workspace" data-editor-workspace>
        <form class="fb-editor-workspace__form" data-post-autosave data-autosave-url="/fixture/autosave" id="post-form">
            <input type="hidden" name="needCSRFToken" value="test-only">
            <input type="hidden" name="autosave_post_id" data-editor-entity-id value="17">
            <input type="hidden" name="is_published" data-editor-published-input value="0">
            <input name="title" value="Заголовок" data-editor-document-title>
            <input name="slug" value="initial">
            <input type="checkbox" name="show_on_home" value="1">
            <button type="submit" data-editor-submit="draft">Draft</button>
            <button type="submit" data-editor-submit="publish">Publish</button>
            <div class="fb-editor-workspace__document">
                <?= $editor->render(['entity_id' => 17, 'content' => $document, 'editor_id' => 'post-editor']) ?>
            </div>
            <div data-editor-outline></div>
            <div data-editor-inspector></div>
        </form>
    </section>
    <form id="kb-form">
        <input name="title" value="Справочная статья">
        <input name="slug" value="guide">
        <input type="checkbox" name="is_published" checked>
        <?= $editor->render([
            'entity_id' => 17, 'content' => '<p>Текст статьи</p>', 'editor_id' => 'kb-editor',
            'field_id' => 'kb-content', 'default_directory' => 'support', 'recovery_scope' => 'support-kb',
        ]) ?>
    </form>
    <?php foreach ($scripts as $asset): ?><script src="<?= htmlSC($asset) ?>"></script><?php endforeach; ?>
</body>
</html>
    <?php
}
