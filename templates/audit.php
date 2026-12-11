<div class="page-head"><div><h1>Denetim izi</h1>
<p class="muted">Kim, ne zaman, ne yaptı. Kayıtlar sonradan değiştirilemez ve silinemez.</p></div></div>
<section class="card">
  <table class="list audit">
    <thead><tr><th>Zaman</th><th>Kullanıcı</th><th>İşlem</th><th>Nesne</th><th>Ayrıntı</th><th>IP</th></tr></thead>
    <tbody>
    <?php foreach ($rows as $r): ?>
      <tr>
        <td class="nowrap"><?= e(fmt_date($r['created_at'], true)) ?></td>
        <td><?= e($r['user_name'] ?? 'sistem') ?></td>
        <td><code><?= e($r['action']) ?></code></td>
        <td><?= e($r['entity']) ?><?= $r['entity_id'] !== null ? ' #' . e($r['entity_id']) : '' ?></td>
        <td class="clip"><code class="small"><?= e($r['detail'] ?? '') ?></code></td>
        <td class="muted small"><?= e($r['ip']) ?></td>
      </tr>
    <?php endforeach; ?>
    </tbody>
  </table>
  <p class="pager">
    <?php if ($page > 1): ?><a href="/audit?page=<?= $page - 1 ?>">← Yeni kayıtlar</a><?php endif; ?>
    <?php if ($more): ?><a href="/audit?page=<?= $page + 1 ?>">Eski kayıtlar →</a><?php endif; ?>
  </p>
</section>
