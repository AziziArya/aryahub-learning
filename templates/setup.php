<h1>Setup</h1>
<p>Checks the server, creates or upgrades the database tables, then creates the first administrator. Safe to run again: applied migrations are skipped.</p>
<table>
<caption>Pre-flight checks</caption>
<thead><tr><th scope="col">Check</th><th scope="col">Result</th><th scope="col">Detail</th></tr></thead>
<tbody>
<?php foreach ($v['checks'] as $c): ?>
<tr><td><?= $e($c['name']) ?></td><td><?= $c['ok'] ? 'OK' : ($c['blocking'] ? 'FAILED' : 'Warning') ?></td><td><?= $e($c['detail']) ?></td></tr>
<?php endforeach; ?>
</tbody>
</table>
<?php if (!empty($v['notice'])): ?><p role="status"><strong><?= $e($v['notice']) ?></strong></p><?php endif; ?>
<?php if ($v['error']): ?><p role="alert"><strong><?= $e($v['error']) ?></strong></p><?php endif; ?>
<?php if ($v['result']): ?>
<h2>Migrations done</h2>
<p>Applied now: <?= $e($v['result']['applied'] ? implode(', ', $v['result']['applied']) : 'nothing (already up to date)') ?></p>
<ul>
<?php foreach ($v['result']['features'] as $name => $f): ?><li>Optional feature <code><?= $e($name) ?></code>: <?= $e($f['status']) ?><?= $f['detail'] ? ' (' . $e($f['detail']) . ')' : '' ?></li><?php endforeach; ?>
</ul>
<?php endif; ?>
<?php if ($v['blocked']): ?>
<p role="alert"><strong>Fix the failed checks above, then reload this page.</strong></p>
<?php else: ?>
<h2>Database</h2>
<p>Pending migrations: <?= $e($v['pending'] ? implode(', ', $v['pending']) : 'none') ?></p>
<form method="post" action="<?= $e($v['base'] ?? '') ?>/setup">
<label for="token">Setup token (from config/config.php)</label>
<input id="token" name="token" type="password" autocomplete="off" required>
<button type="submit">Run migrations</button>
</form>
<?php endif; ?>
<?php if (!empty($v['needsAdmin'])): ?>
<h2>First administrator</h2>
<form method="post" action="<?= $e($v['base'] ?? '') ?>/setup/admin">
<label for="a_token">Setup token</label>
<input id="a_token" name="token" type="password" autocomplete="off" required>
<label for="a_email">Email</label>
<input id="a_email" name="email" type="email" autocomplete="off" required>
<label for="a_name">Display name</label>
<input id="a_name" name="displayName" type="text" maxlength="60">
<label for="a_pw">Password (at least 10 characters)</label>
<input id="a_pw" name="password" type="password" minlength="10" autocomplete="new-password" required>
<button type="submit">Create administrator</button>
</form>
<?php endif; ?>
<p>When finished, set <code>setup_token</code> to an empty string in <code>config/config.php</code> to switch this page off.</p>
