<?php
/**
 * プラグイン：固定ページ
 *
 * - 管理画面（編集者以上）で固定ページを作成・編集・削除（タイトル・スラッグ・本文・表示順・公開/非公開・表示するロール）
 * - 本文の書き方・サニタイズ・エディターは本体の記事と同じ
 * - /page/{スラッグ}（設定で直下の /{スラッグ}）で表示。トップページにもできる。ヘッダーのメニューとサイドバーのウィジェットにリンクを出せる
 */
declare(strict_types=1);

return [
    'name'        => '固定ページ',
    'version'     => '1.2.0',
    'description' => '「このサイトについて」などの固定ページを作成します。/page/{スラッグ} で表示し、ヘッダーのメニューやサイドバーにリンクを出せます。',
    'author'      => 'ISTweak',

    'install' => static function (PluginApi $api): void {
        $t = $api->table('pages');
        $api->db()->exec("
            CREATE TABLE IF NOT EXISTS $t (
                id           INTEGER PRIMARY KEY AUTOINCREMENT,
                title        TEXT    NOT NULL,
                slug         TEXT    NOT NULL UNIQUE,
                content      TEXT    NOT NULL DEFAULT '',
                sort_order   INTEGER NOT NULL DEFAULT 0,
                is_published INTEGER NOT NULL DEFAULT 1,
                show_in_nav  INTEGER NOT NULL DEFAULT 0,
                view_role    TEXT    NOT NULL DEFAULT 'public',
                author_id    INTEGER,
                created_at   TEXT    NOT NULL,
                updated_at   TEXT    NOT NULL
            );
            CREATE INDEX IF NOT EXISTS {$t}_order ON $t (is_published, sort_order, id);
        ");
        require_once __DIR__ . '/PagesPlugin.php';
        PagesPlugin::migrate($api);
    },

    'boot' => static function (PluginApi $api): void {
        require_once __DIR__ . '/PagesPlugin.php';
        PagesPlugin::migrate($api);   // 有効にしたまま更新した場合も列を追加する
        (new PagesPlugin($api))->register();
    },
];
