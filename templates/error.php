<h1><?= $e($v['status'] ?? 500) ?></h1>
<p><?= $e($v['message'] ?? 'Something went wrong.') ?></p>
<?php if (!empty($v['requestId'])): ?><p>Reference: <code><?= $e($v['requestId']) ?></code></p><?php endif; ?>
<p><a href="<?= $e($v['base'] ?? '') ?>/">Back to start</a></p>
