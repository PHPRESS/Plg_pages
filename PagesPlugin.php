<?php
declare(strict_types=1);

/**
 * 固定ページプラグインの本体
 *
 * 閲覧側   GET /page/{slug}           固定ページを表示（見られるロールをページごとに選べる。非公開のページは編集者以上だけ）
 *          GET /{slug}                「直下の URL」をオンにしたとき（/page/{slug} はこちらへ転送）
 *          GET /                      サイト設定でトップページに選んだとき（そのページの URL は / へ転送）
 * 管理画面 /admin/plugin/pages        一覧（?action=new で新規、?id={id} で編集。POST で保存・削除）
 */
final class PagesPlugin
{
    /** スラッグ：半角英小文字・数字・-・_ で 100 文字以内（先頭は英数字） */
    public const SLUG_PATTERN = '/^[a-z0-9][a-z0-9_\-]{0,99}$/';

    /** 管理画面を使えるロール（非公開のページもこのロール以上なら見られる） */
    private const ROLE = 'editor';

    /** 表示するロールの選択肢（値は PluginApi のアクセス権と同じ） */
    public const VIEW_ROLES = [
        'public' => '全員',
        'login'  => 'ログインした人（閲覧者以上）',
        'author' => '投稿者以上',
        'editor' => '編集者以上',
        'admin'  => '管理者のみ',
    ];

    /** テーブルの版（列を追加したら増やす） */
    private const SCHEMA = 2;

    private string $table;

    /** 直下の URL（/{slug}）で表示するか（設定 root_urls） */
    private static bool $rootUrls = false;

    /** トップページに選ばれているページの ID（無ければ 0） */
    private static int $frontId = 0;

    public function __construct(private readonly PluginApi $api)
    {
        $this->table = $api->table('pages');
    }

    /** 古い版のテーブルに列を追加する（何度呼んでも大丈夫） */
    public static function migrate(PluginApi $api): void
    {
        if ((int) $api->setting('schema', '1') >= self::SCHEMA) {
            return;
        }
        $t = $api->table('pages');
        $cols = array_column($api->db()->query("PRAGMA table_info($t)")->fetchAll(), 'name');
        if ($cols && !in_array('view_role', $cols, true)) {
            $api->db()->exec("ALTER TABLE $t ADD COLUMN view_role TEXT NOT NULL DEFAULT 'public'");
        }
        $api->saveSetting('schema', (string) self::SCHEMA);
    }

    public function register(): void
    {
        $api = $this->api;

        self::$rootUrls = $api->setting('root_urls') === '1';
        $front = App::setting('front_page');
        $prefix = $api->frontPageKey('page-');
        self::$frontId = str_starts_with($front, $prefix) ? (int) substr($front, strlen($prefix)) : 0;

        $api->get('/page/{slug}', fn(string $slug) => $this->show($slug));
        if (self::$rootUrls) {
            // 本体やほかのプラグインのページに当たらなかった /{slug} を固定ページとして表示する
            $api->fallback(function (string $path): bool {
                if (!preg_match('#^/([a-z0-9][a-z0-9_\-]{0,99})$#', $path, $m)) {
                    return false;
                }
                $page = $this->bySlug($m[1]);
                if ($page === null) {
                    return false;
                }
                $this->display($page);
            });
        }

        // トップページの候補（サイト設定 → トップページ）。公開中のページ
        foreach ($this->published() as $p) {
            $api->frontPage('page-' . (int) $p['id'], '「' . $p['title'] . '」', function () use ($p): void {
                $page = $this->bySlug((string) $p['slug']);
                if ($page !== null) {
                    $this->display($page, true);
                }
            });
        }

        $api->adminPage('', '固定ページ', fn() => $this->admin(), self::ROLE);

        // ヘッダーのメニュー（「メニューに表示」にした公開中のページ。表示するロールの人にだけ出る）。
        // サイト設定 → ヘッダーで個別に隠せる
        foreach ($this->published() as $p) {
            if ((int) $p['show_in_nav'] === 1) {
                $api->navLink($p['title'], self::pathOf($p), self::viewRole($p));
            }
        }

        // サイドバー：見られる公開中のページの一覧（サイト設定 → サイドバーで並び順・表示を変えられる）
        $api->widget('固定ページ', function (): string {
            $pages = array_values(array_filter($this->published(), fn(array $p) => $this->api->can(self::viewRole($p))));
            return $pages ? $this->api->render('widget', ['pages' => $pages]) : '';
        }, 40);

        // ユーザーを削除したら、作成者の情報だけ外す（ページは残す）
        $api->onUserDeleted(function (array $user): void {
            db_exec("UPDATE {$this->table} SET author_id = NULL WHERE author_id = ?", [(int) $user['id']]);
        });
    }

    /**
     * 固定ページのパス（設置パスなし）。直下の URL がオンなら /{slug}。
     * ただし本体やほかのプラグインのページと重なるスラッグは、表示できるように /page/{slug} のまま
     */
    public static function path(string $slug): string
    {
        return (self::$rootUrls && !self::slugTaken($slug) ? '/' : '/page/') . rawurlencode($slug);
    }

    /** ページの行からパス（トップページに選ばれているページは /） */
    public static function pathOf(array $page): string
    {
        return (int) $page['id'] === self::$frontId ? '/' : self::path((string) $page['slug']);
    }

    public static function rootUrls(): bool
    {
        return self::$rootUrls;
    }

    /** 直下の URL にしたとき、本体やほかのプラグインのページと重なって表示できないスラッグか */
    public static function slugTaken(string $slug): bool
    {
        return Plugins::pathTaken('/' . $slug);
    }

    /** ページの表示するロール（不明な値は安全側の「管理者のみ」にする） */
    public static function viewRole(array $page): string
    {
        $role = (string) ($page['view_role'] ?? 'public');
        return isset(self::VIEW_ROLES[$role]) ? $role : 'admin';
    }

    /** 公開中のページ（表示順） */
    private function published(): array
    {
        static $cache = null;
        return $cache ??= db_all(
            "SELECT id, title, slug, show_in_nav, view_role FROM {$this->table} WHERE is_published = 1 ORDER BY sort_order, id"
        );
    }

    /* ---------------------------------------------------------------
     * 閲覧側
     * --------------------------------------------------------------- */

    /** GET /page/{slug} */
    private function show(string $slug): void
    {
        $page = $this->bySlug($slug) ?? abort(404);
        if ((self::$rootUrls && !self::slugTaken($slug)) || ((int) $page['id'] === self::$frontId && (int) $page['is_published'])) {
            // 直下の URL かトップページで表示する設定なので、そちらへ転送（検索エンジンにも URL の変更を伝える）
            header('Location: ' . url(self::pathOf($page), $_GET), true, 301);
            exit;
        }
        $this->display($page);
    }

    private function bySlug(string $slug): ?array
    {
        return db_one(
            "SELECT p.*, u.display_name AS author_name FROM {$this->table} p LEFT JOIN users u ON u.id = p.author_id WHERE p.slug = ?",
            [$slug]
        );
    }

    /** ページを表示する。$asFront はトップページ（/）として表示するとき */
    private function display(array $page, bool $asFront = false): never
    {
        if (!$asFront && (int) $page['id'] === self::$frontId && (int) $page['is_published']) {
            header('Location: ' . url('/', $_GET), true, 301);
            exit;
        }
        $canEdit = Auth::atLeast(self::ROLE);
        // 非公開のページは編集者以上だけ（それ以外の人には 404）。公開中で表示するロールに足りない人には 403
        $need = (int) $page['is_published'] ? self::viewRole($page) : self::ROLE;
        if (!$canEdit && !$this->api->can($need)) {
            abort((int) $page['is_published'] ? 403 : 404);
        }
        $this->api->view('page', [
            'page'    => $page,
            'html'    => Html::render((string) $page['content']),
            'canEdit' => $canEdit,
            'isHome'  => $asFront,
        ], $asFront ? '' : $page['title']);
    }

    /* ---------------------------------------------------------------
     * 管理画面
     * --------------------------------------------------------------- */

    private function admin(): void
    {
        if (($_SERVER['REQUEST_METHOD'] ?? 'GET') === 'POST') {
            match (input('action')) {
                'save'     => $this->save(),
                'settings' => $this->saveSettings(),
                'delete'   => $this->destroy(),
                default    => abort(400),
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
            'is_published' => 1, 'show_in_nav' => 0, 'view_role' => 'public', 'created_at' => null, 'updated_at' => null,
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
            'view_role'    => input('view_role', 'public'),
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
        } elseif (self::$rootUrls && self::slugTaken($data['slug'])) {
            $errors[] = '「/' . $data['slug'] . '」は本体かほかのプラグインのページで使われているので、このスラッグは使えません（直下の URL にしないなら使えます）。';
        }
        if (strlen($data['content']) > 1_000_000) {
            $errors[] = '本文が長すぎます。';
        }
        if ($data['sort_order'] < -100000 || $data['sort_order'] > 100000) {
            $errors[] = '表示順は -100000〜100000 の数値で入力してください。';
        }
        if (!isset(self::VIEW_ROLES[$data['view_role']])) {
            $errors[] = '表示するロールを選んでください。';
        }
        if ($errors) {
            $this->form(['id' => $current['id'] ?? null, 'created_at' => $current['created_at'] ?? null,
                'updated_at' => $current['updated_at'] ?? null] + $data, $errors);
        }

        $now = now();
        if ($current === null) {
            db_exec(
                "INSERT INTO {$this->table} (title, slug, content, sort_order, is_published, show_in_nav, view_role, author_id, created_at, updated_at)
                 VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$data['title'], $data['slug'], $data['content'], $data['sort_order'], $data['is_published'],
                 $data['show_in_nav'], $data['view_role'], current_user()['id'] ?? null, $now, $now]
            );
            $id = (int) db()->lastInsertId();
            $msg = '固定ページを作成しました。';
        } else {
            db_exec(
                "UPDATE {$this->table} SET title = ?, slug = ?, content = ?, sort_order = ?, is_published = ?, show_in_nav = ?, view_role = ?, updated_at = ?
                  WHERE id = ?",
                [$data['title'], $data['slug'], $data['content'], $data['sort_order'], $data['is_published'],
                 $data['show_in_nav'], $data['view_role'], $now, $id]
            );
            $msg = '固定ページを更新しました。';
        }
        Backup::run();
        flash('success', $msg);
        redirect('/admin/plugin/' . $this->api->id, ['id' => $id]);
    }

    /** 一覧画面の設定（直下の URL） */
    private function saveSettings(): never
    {
        $this->api->saveSetting('root_urls', checked('root_urls') ? '1' : '0');
        flash('success', 'URL の設定を保存しました。');
        redirect('/admin/plugin/' . $this->api->id);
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
