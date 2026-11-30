<?php
/**
 * @var PluginApi $api
 * @var array $pages
 */
?>
<div class="adm-head">
  <h1 class="adm-head__title">固定ページ <span class="muted small">（<?= count($pages) ?> 件）</span></h1>
  <a class="btn btn--primary" href="<?= e($api->adminUrl('', ['action' => 'new'])) ?>">＋ 新規追加</a>
</div>

<?php if (!$pages): ?>
  <p class="empty-box">固定ページはまだありません。「＋ 新規追加」から作成してください。</p>
<?php else: ?>
  <div class="table-wrap">
    <table class="table">
      <thead>
        <tr><th>タイトル</th><th>URL</th><th class="nowrap">表示順</th><th>状態</th><th>更新日</th><th class="actions-col"><span class="visually-hidden">操作</span></th></tr>
      </thead>
      <tbody>
        <?php foreach ($pages as $p): $edit = $api->adminUrl('', ['id' => (int) $p['id']]); ?>
          <tr>
            <td class="table__title"><a href="<?= e($edit) ?>"><?= e($p['title']) ?></a></td>
            <td data-label="URL"><code><?= e(PagesPlugin::path($p['slug'])) ?></code></td>
            <td data-label="表示順"><?= (int) $p['sort_order'] ?></td>
            <td data-label="状態">
              <?php if ((int) $p['is_published']): ?>
                <span class="badge badge--primary">公開</span>
              <?php else: ?>
                <span class="badge">非公開</span>
              <?php endif; ?>
              <?php if (PagesPlugin::viewRole($p) !== 'public'): ?><span class="badge"><?= e(PagesPlugin::VIEW_ROLES[PagesPlugin::viewRole($p)]) ?></span><?php endif; ?>
              <?php if ((int) $p['show_in_nav']): ?><span class="badge badge--accent">メニュー</span><?php endif; ?>
            </td>
            <td data-label="更新日" class="nowrap"><?= e(fmt_date($p['updated_at'], 'Y.m.d H:i')) ?></td>
            <td class="actions">
              <a class="btn btn--sm" href="<?= e($api->url(PagesPlugin::path($p['slug']))) ?>" target="_blank" rel="noopener">表示</a>
              <a class="btn btn--sm" href="<?= e($edit) ?>">編集</a>
              <form class="inline-form" method="post" action="<?= e($api->adminUrl()) ?>"
                    data-confirm="「<?= e($p['title']) ?>」を削除します。元に戻せません。よろしいですか？">
                <?= csrf_field() ?>
                <input type="hidden" name="action" value="delete">
                <input type="hidden" name="id" value="<?= (int) $p['id'] ?>">
                <button class="btn btn--sm btn--danger" type="submit">削除</button>
              </form>
            </td>
          </tr>
        <?php endforeach; ?>
      </tbody>
    </table>
  </div>
  <p class="form-help">表示順の小さいものから、ヘッダーのメニューとサイドバーの「固定ページ」に並びます。
    メニューやウィジェットの表示・非表示は「サイト設定」でも変えられます。</p>
<?php endif; ?>
