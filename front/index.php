<?php
include('../../../inc/includes.php');
require_once GLPI_ROOT . '/plugins/assignature/inc/request.class.php';

Session::checkRight(PluginAssignatureProfile::RIGHT_VIEW, READ);
$userId = (int) Session::getLoginUserID();
$status = (string) ($_GET['status'] ?? 'pending');
if (!in_array($status, ['', 'pending', 'done'], true)) {
    $status = 'pending';
}
$sources = PluginAssignatureSource::all(true);
$sourceIds = array_map('intval', array_column($sources, 'id'));
// A Fonte escolhida fica salva para o usuário; sem escolha na URL, abre como ele deixou.
if (isset($_GET['source'])) {
    $sourceId = max(0, (int) $_GET['source']);
    if ($sourceId === 0 || in_array($sourceId, $sourceIds, true)) {
        PluginAssignatureScope::savePreferredSource($userId, $sourceId);
    }
} else {
    $sourceId = PluginAssignatureScope::preferredSource($userId);
    if (!in_array($sourceId, $sourceIds, true)) {
        $sourceId = 0;
    }
}
// A ordem escolhida vale enquanto o usuário estiver logado.
$sort = (string) ($_GET['sort'] ?? ($_SESSION['plugin_assignature_sort'] ?? ''));
if (!isset(PluginAssignatureRequest::SORTS[$sort])) {
    $sort = (string) array_key_first(PluginAssignatureRequest::SORTS);
}
$_SESSION['plugin_assignature_sort'] = $sort;
// A lista abre com o que já está gravado; a página consulta as fontes logo depois (changes.php).
$allRequests = PluginAssignatureRequest::visible($userId, '', $sourceId);
$fingerprint = PluginAssignatureRequest::fingerprint($allRequests);
$requests = $status === '' ? $allRequests : array_values(array_filter(
    $allRequests,
    static fn (array $request): bool => (string) $request['status'] === $status
));
$requests = PluginAssignatureRequest::sort($requests, $sort);
$technicians = PluginAssignatureRequest::technicianNames($requests);
$hasSelectable = false;
foreach ($requests as $request) {
    if ((string) $request['status'] === 'pending' && (int) ($request['batches_id'] ?? 0) === 0
        && PluginAssignatureScope::canSign($userId, (int) $request['sources_id'])) {
        $hasSelectable = true;
        break;
    }
}
Html::header('Assignat-ure', $_SERVER['PHP_SELF'], 'tools', 'PluginAssignatureApp');
echo "<script>document.title = 'Assignat-ure';</script>";
?>
<main class="as-page" data-request-watch data-fingerprint="<?= assignature_h($fingerprint) ?>" data-source="<?= $sourceId ?>">
    <header class="as-page-head"><div class="as-head-brand"><img src="<?= assignature_h(assignature_logo_url()) ?>" alt="" class="as-head-logo"><div><p class="as-eyebrow">[URE] Assignat-ure</p><h1>Assinaturas</h1><p>Pedidos de assinatura dos plugins conectados.</p></div></div>
        <?php if (PluginAssignatureApp::canAdmin()): ?><a class="as-button as-button-light" href="<?= assignature_h(assignature_url('/front/admin.php')) ?>">Administração</a><?php endif; ?>
    </header>
    <?php if (PluginAssignatureApp::canAdmin()): foreach ($sources as $source): if ((string) ($source['last_error'] ?? '') !== ''): ?>
        <div class="as-warning">Falha ao sincronizar <?= assignature_h($source['name']) ?>: <?= assignature_h($source['last_error']) ?>. Verifique a URL e o token em <a href="<?= assignature_h(assignature_url('/front/admin.php?source=' . (int) $source['id'])) ?>">Administração</a>.</div>
    <?php endif; endforeach; endif; ?>
    <div class="as-tabs"><a href="?status=&amp;source=<?= $sourceId ?>" class="<?= $status === '' ? 'is-active' : '' ?>">Todas</a><a href="?status=pending&amp;source=<?= $sourceId ?>" class="<?= $status === 'pending' ? 'is-active' : '' ?>">Pendentes</a><a href="?status=done&amp;source=<?= $sourceId ?>" class="<?= $status === 'done' ? 'is-active' : '' ?>">Concluídas</a></div>
    <div class="as-filter-row"><?php if ($hasSelectable): ?><div class="as-batch-entry" data-batch-entry><button type="button" class="as-button as-button-light" data-batch-start><i class="ti ti-checkbox"></i> Assinar em lote</button></div><?php endif; ?><form method="get" class="as-filter"><label>Ordenar por<select name="sort" onchange="this.form.submit()"><?php foreach (PluginAssignatureRequest::SORTS as $sortKey => $sortLabel): ?><option value="<?= $sortKey ?>" <?= $sort === $sortKey ? 'selected' : '' ?>><?= assignature_h($sortLabel) ?></option><?php endforeach; ?></select></label><label>Fonte<select name="source" onchange="this.form.submit()"><option value="0">Todas as fontes</option><?php foreach ($sources as $source): if (!PluginAssignatureScope::canSee($userId, (int) $source['id'], 'pending') && !PluginAssignatureScope::canSee($userId, (int) $source['id'], 'done')) { continue; } ?><option value="<?= (int) $source['id'] ?>" <?= $sourceId === (int) $source['id'] ? 'selected' : '' ?>><?= assignature_h($source['name']) ?></option><?php endforeach; ?></select></label><input type="hidden" name="status" value="<?= assignature_h($status) ?>"></form></div>
    <?php if ($requests === []): ?><div class="as-empty"><div class="as-empty-icon"><i class="ti ti-signature"></i></div><h2>Nenhuma assinatura para mostrar</h2><p>Quando houver pedidos nas fontes liberadas para você, eles aparecerão aqui.</p></div><?php else: ?>
        <div class="as-search"><i class="ti ti-search" aria-hidden="true"></i><input type="search" data-request-search placeholder="Pesquisar escola, card, quem assinou ou técnico..." autocomplete="off" aria-label="Pesquisar assinaturas"><span class="as-search-count" data-request-search-count hidden></span></div>
        <form id="as-batch-select" method="get" action="<?= assignature_h(assignature_url('/front/batch.php')) ?>" class="as-batch-toolbar" data-batch-select hidden><div><strong>Selecione os cards</strong><span>A mesma pessoa vai assinar todos os escolhidos.</span></div><div class="as-inline-actions"><button type="button" class="as-text-button" data-select-all>Selecionar todos</button><button type="button" class="as-text-button" data-batch-cancel>Cancelar</button><button type="submit" class="as-button" data-batch-button disabled>Continuar com selecionados <span data-selected-count>0</span></button></div></form>
        <div class="as-request-grid">
        <?php foreach ($requests as $request):
            $selectable = (string) $request['status'] === 'pending'
                && (int) ($request['batches_id'] ?? 0) === 0
                && PluginAssignatureScope::canSign($userId, (int) $request['sources_id']);
            $isTralla = (string) ($request['source_slug'] ?? '') === 'tralla';
        ?>
            <article class="as-request">
                <div class="as-request-top">
                    <span class="as-source-chip"><?= assignature_h($request['source_name']) ?></span>
                    <span class="as-status <?= $request['status'] === 'done' ? 'is-done' : 'is-pending' ?>"><?= $request['status'] === 'done' ? 'Assinado' : ((int) ($request['batches_id'] ?? 0) > 0 ? PluginAssignatureRequest::waitingLabel((int) $request['batches_id']) : PluginAssignatureRequest::pendingLabel($request)) ?></span>
                </div>
                <div class="as-request-reference"><i class="ti ti-id"></i><span><?= $isTralla ? 'Card do quadro' : 'Referência de origem' ?></span><strong>#<?= assignature_h($request['code']) ?></strong></div>
                <a class="as-request-link" href="<?= assignature_h(assignature_url('/front/request.php?id=' . (int) $request['id'])) ?>"><strong><?= assignature_h($request['title']) ?></strong><p><?= assignature_h($request['summary']) ?></p></a>
                <?php if ((string) $request['status'] === 'done'):
                    $signerName = trim((string) $request['signer_name']);
                    $signedAt = strtotime((string) ($request['signed_at'] ?? '')) ?: 0;
                    $technicianName = $technicians[(int) ($request['batches_id'] ?? 0)] ?? '';
                ?>
                <div class="as-request-signer">
                    <div><i class="ti ti-writing-sign" aria-hidden="true"></i><span><?php if ($signerName !== ''): ?>Assinado por <strong><?= assignature_h($signerName) ?></strong><?php else: ?>Assinado no termo enviado<?php endif; ?></span></div>
                    <?php if ($signedAt > 0): ?><div><i class="ti ti-calendar-check" aria-hidden="true"></i><span><?= date('d/m/Y H:i', $signedAt) ?></span></div><?php endif; ?>
                    <?php if ($technicianName !== ''): ?><div><i class="ti ti-user" aria-hidden="true"></i><span>Técnico: <?= assignature_h($technicianName) ?></span></div><?php endif; ?>
                </div>
                <?php endif; ?>
                <div class="as-request-bottom"><span>Assinatura #<?= (int) $request['id'] ?></span>
                    <?php if ($selectable): ?>
                        <a href="<?= assignature_h(assignature_url('/front/request.php?id=' . (int) $request['id'])) ?>" data-single-action>Assinar <i class="ti ti-arrow-right"></i></a>
                        <label class="as-select-request" data-batch-option hidden><input type="checkbox" name="ids[]" value="<?= (int) $request['id'] ?>" form="as-batch-select" data-batch-check><span data-check-label>Selecionar</span></label>
                    <?php else: ?>
                        <a href="<?= assignature_h(assignature_url('/front/request.php?id=' . (int) $request['id'])) ?>"><?= $request['status'] === 'done' ? 'Ver comprovante' : 'Visualizar' ?> <i class="ti ti-arrow-right"></i></a>
                    <?php endif; ?>
                </div>
            </article>
        <?php endforeach; ?>
        </div>
        <div class="as-empty" data-request-search-empty hidden><div class="as-empty-icon"><i class="ti ti-search"></i></div><h2>Nenhuma assinatura encontrada</h2><p>Nenhum pedido corresponde à pesquisa. Tente outro termo.</p></div>
    <?php endif; ?>
</main>
<?php Html::footer(); ?>
