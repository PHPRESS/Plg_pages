<?php
/**
 * @var PluginApi $api
 * @var array $pages
 */
?>
<ul class="widget-list">
  <?php foreach ($pages as $p): ?>
    <li><a class="widget-list__link" href="<?= e($api->url(PagesPlugin::path($p['slug']))) ?>"><span class="widget-list__text"><?= e($p['title']) ?></span></a></li>
  <?php endforeach; ?>
</ul>
