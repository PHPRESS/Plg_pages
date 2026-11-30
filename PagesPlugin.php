<?php
declare(strict_types=1);

/**
 * 固定ページプラグインの本体
 *
 * 閲覧側   GET /page/{slug}           固定ページを表示（非公開のページは編集者以上だけが見られる）
 * 管理画面 /admin/plugin/pages        一覧（?action=new で新規、?id={id} で編集。POST で保存・削除）
 */
final class PagesPlugin
{
    /** スラッグ：半角英小文字・数字・-・_ で 100 文字以内（先頭は英数字） */
    public const SLUG_PATTERN = '/^[a-z0-9][a-z0-9_\-]{0,99}$/';

    /** 管理画面を使えるロール */
    private const ROLE = 'editor';

    private string $table;

    public function __construct(private readonly PluginApi $api)
    {
        $this->table = $api->table('pages');
    }

    public function register(): void
    {
        $api = $this->api;

        $api->get('/page/{slug}', fn(string $slug) => $this->show($slug));

        $api->adminPage('', '固定ページ', fn() => $this->admin(), self::ROLE);

        // ヘッダーのメニュー（「メニューに表示」にした公開中のページ）。サイト設定 → ヘッダーで個別に隠せる
        foreach ($this->published() as $p) {
            if ((int) $p['show_in_nav'] === 1) {
                $api->navLink($p['title'], self::path($p['slug']));
            }
        }

        // サイドバー：公開中のページの一覧（サイト設定 → サイドバーで並び順・表示を変えられる）
        $api->widget('固定ページ', function (): string {
            $pages = $this->published();
            return $pages ? $this->api->render('widget', ['pages' => $pages]) : '';
        }, 40);

        // ユーザーを削除したら、作成者の情報だけ外す（ページは残す）
        $api->onUserDeleted(function (array $user): void {
            db_exec("UPDATE {$this->table} SET author_id = NULL WHERE author_id = ?", [(int) $user['id']]);
        });
    }

    /** 固定ページのパス（設置パスなし） */
    public static function path(string $slug): string
    {
        return '/page/' . rawurlencode($slug);
    }

    /** 公開中のページ（表示順） */
    private function published(): array
    {
        static $cache = null;
        return $cache ??= db_all(
            "SELECT id, title, slug, show_in_nav FROM {$this->table} WHERE is_published = 1 ORDER BY sort_order, id"
        );
    }

    /* ---------------------------------------------------------------
     * 閲覧側
     * --------------------------------------------------------------- */

    private function show(string $slug): void
    {
        $page = db_one(
            "SELECT p.*, u.display_name AS author_name FROM {$this->table} p LEFT JOIN users u ON u.id = p.author_id WHERE p.slug = ?",
            [$slug]
        );
        $canEdit = Auth::atLeast(self::ROLE);
        if ($page === null || (!(int) $page['is_published'] && !$canEdit)) {
            abort(404);
        }
        $this->api->view('page', [
            'page'    => $page,
            'html'    => Html::render((string) $page['content']),
            'canEdit' => $canEdit,
        ], $page['title']);
    }

    /* ---------------------------------------------------------------
     * 管理画面
     * --------------------------------------------------------------- */

    private function admin(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            match (input('action')) {
                'save'   => $this->save(),
                'delete' => $this->destroy(),
                default  => abort(400),
            };
            return;
        }
        if (query('action') === 'new') {
            $this->form($this->blank());
        }
        if (query('id') !== '') {
            $this->form($this->find((int) query('id')));
        }
        $this->api->adminView('admin_list', [
            'pages' => db_all(
                "SELECT p.*, u.display_name AS author_name FROM {$this->table} p
                   LEFT JOIN users u ON u.id = p.author_id ORDER BY p.sort_order, p.id"
            ),
        ], '固定ページ');
    }

    private function blank(): array
    {
        $next = (int) db_val("SELECT COALESCE(MAX(sort_order), 0) + 10 FROM {$this->table}");
        return [
            'id' => null, 'title' => '', 'slug' => '', 'content' => '', 'sort_order' => $next,
            'is_published' => 1, 'show_in_nav' => 0, 'created_at' => null, 'updated_at' => null,
        ];
    }

    private function find(int $id): array
    {
        return db_one("SELECT * FROM {$this->table} WHERE id = ?", [$id]) ?? abort(404);
    }

    private function save(): never
    {
        $id = (int) input('id');
        $current = $id > 0 ? $this->find($id) : null;
        $content = is_string($_POST['content'] ?? null) ? $_POST['content'] : '';
        $data = [
            'title'        => input('title'),
            'slug'         => strtolower(input('slug')),
            'content'      => rtrim(str_replace(["\r\n", "\r"], "\n", $content)),
            'sort_order'   => (int) input('sort_order'),
            'is_published' => checked('is_published') ? 1 : 0,
            'show_in_nav'  => checked('show_in_nav') ? 1 : 0,
        ];

        $errors = [];
        if ($data['title'] === '') {
            $errors[] = 'タイトルを入力してください。';
        } elseif (mb_strlen($data['title']) > 200) {
            $errors[] = 'タイトルは 200 文字以内で入力してください。';
        }
        if ($data['slug'] === '') {
            $errors[] = 'スラッグを入力してください。';
        } elseif (!preg_match(self::SLUG_PATTERN, $data['slug'])) {
            $errors[] = 'スラッグは半角英小文字・数字・ハイフン（-）・アンダースコア（_）で 100 文字以内にしてください（先頭は英数字）。';
        } elseif (db_val("SELECT 1 FROM {$this->table} WHERE slug = ? AND id <> ?", [$data['slug'], $id])) {
            $errors[] = 'このスラッグはほかのページで使われています。';
        }
        if (strlen($data['content']) > 1_000_000) {
            $errors[] = '本文が長すぎます。';
        }
        if ($data['sort_order'] < -100000 || $data['sort_order'] > 100000) {
            $errors[] = '表示順は -100000〜100000 の数値で入力してください。';
        }
        if ($errors) {
            $this->form(['id' => $current['id'] ?? null, 'created_at' => $current['created_at'] ?? null,
                'updated_at' => $current['updated_at'] ?? null] + $data, $errors);
        }

        $now = now();
        if ($current === null) {
            db_exec(
                "INSERT INTO {$this->table} (title, slug, content, sort_order, is_published, show_in_nav, author_id, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$data['title'], $data['slug'], $data['content'], $data['sort_order'], $data['is_published'],
                 $data['show_in_nav'], current_user()['id'] ?? null, $now, $now]
            );
            $id = (int) db()->lastInsertId();
            $msg = '固定ページを作成しました。';
        } else {
            db_exec(
                "UPDATE {$this->table} SET title = ?, slug = ?, content = ?, sort_order = ?, is_published = ?, show_in_nav = ?, updated_at = ?
                  WHERE id = ?",
                [$data['title'], $data['slug'], $data['content'], $data['sort_order'], $data['is_published'],
                 $data['show_in_nav'], $now, $id]
            );
            $msg = '固定ページを更新しました。';
        }
        Backup::run();
        flash('success', $msg);
        redirect('/admin/plugin/' . $this->api->id, ['id' => $id]);
    }

    private function destroy(): never
    {
        $page = $this->find((int) input('id'));
        db_exec("DELETE FROM {$this->table} WHERE id = ?", [$page['id']]);
        Backup::run();
        flash('success', '「' . $page['title'] . '」を削除しました。');
        redirect('/admin/plugin/' . $this->api->id);
    }

    private function form(array $page, array $errors = []): never
    {
        if ($errors) {
            http_response_code(422);
        }
        $this->api->adminView('admin_form', [
            'page'   => $page,
            'errors' => $errors,
        ], $page['id'] ? '固定ページを編集' : '固定ページを追加');
    }
}
