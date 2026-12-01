<?php
if (!defined('GLPI_ROOT')) {
    die('Acesso direto não permitido.');
}
require_once __DIR__ . '/batch.class.php';

/**
 * Assinatura por link (Google Apps Script, ver appscript/README.md).
 * O GLPI é interno: é sempre ele que chama o script, nunca o contrário.
 */
class PluginAssignatureRemote
{
    private const SETTINGS = 'glpi_plugin_assignature_settings';
    public const LINK_DAYS = 7;
    /** Página de assinatura (docs/assinar): abre mesmo com conta Google conectada no navegador. */
    private const SIGN_PAGE = 'https://ure-jales-glpi.github.io/assignat-ure/assinar/';

    private static function settings(): array
    {
        global $DB;
        $row = $DB->request(['FROM' => self::SETTINGS, 'LIMIT' => 1])->current();
        return is_array($row) ? $row : [];
    }

    public static function url(): string
    {
        return (string) (self::settings()['appscript_url'] ?? '');
    }

    private static function secret(): string
    {
        $encrypted = (string) (self::settings()['appscript_secret_encrypted'] ?? '');
        return $encrypted === '' ? '' : (string) (new GLPIKey())->decrypt($encrypted);
    }

    public static function configured(): bool
    {
        return self::url() !== '' && self::secret() !== '';
    }

    /** E-mail que recebe cópia de todo termo do Tralla assinado na tela. */
    public static function copyEmail(): string
    {
        return (string) (self::settings()['receipt_copy_email'] ?? '');
    }

    /** E-mail que recebe cópia de todo e-mail de termo do Tralla: link para assinar, reenvio e termo assinado. */
    public static function allCopyEmail(): string
    {
        return (string) (Config::getConfigurationValues('plugin:assignature', ['all_copy_email'])['all_copy_email'] ?? '');
    }

    public static function saveAllCopyEmail(string $email): void
    {
        $email = strtolower(trim($email));
        if ($email !== '' && (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false)) {
            throw new RuntimeException('Informe um e-mail válido para a cópia de todos os e-mails.');
        }
        Config::setConfigurationValues('plugin:assignature', ['all_copy_email' => $email]);
    }

    /** Cópia fixa, sem repetir quem já recebe. Só para pedidos do Tralla: as outras fontes ficam separadas. */
    private static function copyFor(array $requests, array $to): array
    {
        $copy = strtolower(trim(self::allCopyEmail()));
        if ($copy === '' || in_array($copy, array_map(static fn (string $email): string => strtolower(trim($email)), $to), true)) {
            return [];
        }
        foreach ($requests as $request) {
            $source = PluginAssignatureSource::get((int) $request['sources_id']);
            if ($source === null || (string) $source['adapter'] !== 'tralla') {
                return [];
            }
        }
        return $requests === [] ? [] : [$copy];
    }

    public static function saveCopyEmail(string $email): void
    {
        global $DB;
        $email = strtolower(trim($email));
        if ($email !== '' && filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Informe um e-mail válido para a cópia dos termos.');
        }
        $row = $DB->request(['SELECT' => ['id'], 'FROM' => self::SETTINGS, 'LIMIT' => 1])->current();
        if (is_array($row)) {
            $DB->update(self::SETTINGS, ['receipt_copy_email' => $email], ['id' => (int) $row['id']]);
        } else {
            $DB->insert(self::SETTINGS, ['receipt_copy_email' => $email]);
        }
    }

    /**
     * Destinos do termo assinado na tela: nos pedidos do Tralla, a cópia fixa e os e-mails
     * cadastrados para a escola do card (Contatos do Tralla, guardados no pedido).
     */
    private static function receiptRecipients(array $requests): array
    {
        $emails = [];
        foreach ($requests as $request) {
            $source = PluginAssignatureSource::get((int) $request['sources_id']);
            if ($source === null || (string) $source['adapter'] !== 'tralla') {
                continue;
            }
            $emails[] = self::copyEmail();
            $payload = json_decode((string) ($request['payload_json'] ?? ''), true);
            foreach ((array) ($payload['contacts']['email'] ?? []) as $contact) {
                $emails[] = is_array($contact) ? (string) ($contact['email'] ?? '') : '';
            }
        }
        $emails = array_map(static fn (string $email): string => strtolower(trim($email)), $emails);
        return array_values(array_unique(array_filter($emails,
            static fn (string $email): bool => filter_var($email, FILTER_VALIDATE_EMAIL) !== false)));
    }

    /** Envia o termo recém-assinado na tela. Falhou: a tarefa automática tenta de novo. */
    public static function deliverReceipt(int $batchId): array
    {
        global $DB;
        $recipients = self::receiptRecipients(PluginAssignatureBatch::requests($batchId));
        if ($recipients === []) {
            return [];
        }
        $DB->update(PluginAssignatureBatch::TABLE, ['receipt_recipients' => implode(',', $recipients)], ['id' => $batchId]);
        self::sendReceipt(PluginAssignatureBatch::get($batchId));
        return $recipients;
    }

    /**
     * Reenvia o termo assinado (PDF com o relatório das máquinas) a quem já recebeu e às cópias.
     *
     * @return string[] destinatários
     */
    public static function resendReceipt(int $batchId): array
    {
        $batch = PluginAssignatureBatch::get($batchId);
        if ($batch === null || (string) $batch['status'] !== 'done' || (string) $batch['method'] !== 'digital') {
            throw new RuntimeException('Só termos assinados na tela ou pelo link podem ser reenviados por e-mail.');
        }
        $to = array_values(array_unique(array_filter(array_merge(
            [(string) $batch['signer_email']], explode(',', (string) ($batch['receipt_recipients'] ?? ''))
        ))));
        if ($to === []) {
            // Termo antigo, sem destinatário guardado: usa os da escola do card.
            $to = self::deliverReceipt($batchId);
            if ($to === []) {
                throw new RuntimeException('Este termo não tem e-mail de destino. Abra o termo e use "Enviar para outro e-mail".');
            }
            return $to;
        }
        self::sendReceipt($batch);
        return $to;
    }

    /** Cópia avulsa para um e-mail digitado depois da assinatura. */
    public static function sendCopy(int $batchId, string $email): void
    {
        global $DB;
        $email = strtolower(trim($email));
        if (mb_strlen($email) > 255 || filter_var($email, FILTER_VALIDATE_EMAIL) === false) {
            throw new RuntimeException('Informe um e-mail válido.');
        }
        $batch = PluginAssignatureBatch::get($batchId);
        if ($batch === null || (string) $batch['status'] !== 'done' || (string) $batch['method'] !== 'digital') {
            throw new RuntimeException('Só termos assinados na tela podem ser enviados por e-mail.');
        }
        self::sendReceipt($batch, [$email]);
        $sent = array_filter(explode(',', (string) ($batch['receipt_recipients'] ?? '')));
        if (!in_array($email, $sent, true) && !empty($batch['remote_receipt_sent_at'])) {
            $sent[] = $email;
            $DB->update(PluginAssignatureBatch::TABLE, ['receipt_recipients' => implode(',', $sent)], ['id' => $batchId]);
        }
    }

    public static function validUrl(string $url): bool
    {
        return preg_match('~^https://script\.google\.com/(a/macros/[A-Za-z0-9.-]+/|macros/)s/[A-Za-z0-9_-]+/exec$~D', $url) === 1;
    }

    /** Segredo em branco mantém o atual; URL em branco desliga a opção. */
    public static function saveSettings(string $url, string $secret): void
    {
        global $DB;
        $url = trim($url);
        if ($url !== '' && !self::validUrl($url)) {
            throw new RuntimeException('Use a URL do App da Web, que começa com https://script.google.com e termina em /exec.');
        }
        $values = ['appscript_url' => $url];
        if (trim($secret) !== '') {
            $values['appscript_secret_encrypted'] = (new GLPIKey())->encrypt(trim($secret));
        }
        $row = $DB->request(['SELECT' => ['id'], 'FROM' => self::SETTINGS, 'LIMIT' => 1])->current();
        if (is_array($row)) {
            $DB->update(self::SETTINGS, $values, ['id' => (int) $row['id']]);
        } else {
            $DB->insert(self::SETTINGS, $values);
        }
    }

    /**
     * E-mails cadastrados nas entidades dos pedidos (Contatos do Tralla). A opção só existe
     * quando todos os pedidos vêm do Tralla: nas demais fontes o e-mail é sempre digitado.
     *
     * @return array{available: bool, emails: array<string, string>, missing: string[]}
     */
    public static function entityEmails(array $requests): array
    {
        $result = ['available' => false, 'emails' => [], 'missing' => []];
        $sources = [];
        foreach ($requests as $request) {
            $source = PluginAssignatureSource::get((int) $request['sources_id']);
            if ($source === null || (string) $source['adapter'] !== 'tralla') {
                return $result;
            }
            $sources[(int) $request['id']] = $source;
        }
        $result['available'] = $requests !== [];
        $missing = [];
        foreach ($requests as $request) {
            try {
                $detail = PluginAssignatureSource::api($sources[(int) $request['id']], 'GET', ['card' => $request['external_id']]);
            } catch (Throwable $e) {
                continue;
            }
            $entity = trim((string) ($detail['entity']['name'] ?? ''));
            $contacts = (array) ($detail['contacts']['email'] ?? []);
            if ($contacts === []) {
                $missing[$entity !== '' ? $entity : (string) $request['code']] = true;
            }
            foreach ($contacts as $contact) {
                $email = (string) ($contact['email'] ?? '');
                $name = trim((string) ($contact['name'] ?? ''));
                if ($email !== '') {
                    $result['emails'][$email] = implode(' · ', array_filter([$entity, $name, $email]));
                }
            }
        }
        $result['missing'] = array_keys($missing);
        return $result;
    }

    /** O token e o script vão depois do #: o navegador não envia essa parte ao GitHub. */
    private static function signLink(string $token): string
    {
        $script = preg_replace('~^https://script\.google\.com/|/exec$~D', '', self::url());
        return self::SIGN_PAGE . '#s=' . $script . '&t=' . rawurlencode($token);
    }

    public static function test(): void
    {
        self::call('ping');
    }

    private static function call(string $action, array $payload = []): array
    {
        if (!self::configured()) {
            throw new RuntimeException('Configure a URL e o segredo do Apps Script na administração.');
        }
        $handle = curl_init(self::url());
        if ($handle === false) {
            throw new RuntimeException('Não foi possível iniciar a conexão com o Google.');
        }
        curl_setopt_array($handle, [
            CURLOPT_POST => true,
            CURLOPT_POSTFIELDS => json_encode(['secret' => self::secret(), 'action' => $action] + $payload,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE),
            CURLOPT_HTTPHEADER => ['Content-Type: application/json'],
            // O Apps Script responde com um redirecionamento para o resultado.
            CURLOPT_FOLLOWLOCATION => true,
            CURLOPT_MAXREDIRS => 5,
            CURLOPT_RETURNTRANSFER => true,
            CURLOPT_CONNECTTIMEOUT => 10,
            CURLOPT_TIMEOUT => 60,
        ]);
        $response = curl_exec($handle);
        $error = curl_error($handle);
        curl_close($handle);
        if ($response === false) {
            throw new RuntimeException('Conexão com o Apps Script falhou: ' . $error);
        }
        $data = json_decode((string) $response, true);
        if (!is_array($data)) {
            throw new RuntimeException('O Apps Script não respondeu como esperado. Confira a URL e se ele foi publicado para "qualquer pessoa".');
        }
        if (empty($data['ok'])) {
            throw new RuntimeException('Apps Script: ' . mb_substr((string) ($data['error'] ?? 'erro desconhecido'), 0, 200));
        }
        return $data;
    }

    /** Mesmo conteúdo do termo impresso, sem documentos nem assinaturas. */
    private static function term(array $batch, array $requests): array
    {
        $context = PluginAssignatureBatch::termContext($requests);
        return [
            'batch_id' => (int) $batch['id'],
            'date' => PluginAssignatureBatch::formatDate((string) $batch['created_at'], true),
            'technician' => PluginAssignatureBatch::technicianName($batch),
            'sources' => (string) $context['sources'],
            'boards' => (string) $context['boards'],
            'labels' => PluginAssignatureBatch::termLabels($requests),
            'rows' => array_map(static fn (array $row): array => [
                'code' => (string) $row['code'], 'name' => (string) $row['name'],
                'status' => (string) $row['status'], 'report' => (string) $row['report'],
            ], PluginAssignatureBatch::termRows($requests)),
        ];
    }

    /**
     * Publica o termo no script e envia o link. Reenviar renova a validade e mantém o link.
     * Retorna false, sem enviar, quando o termo já foi assinado pelo link.
     */
    public static function send(int $batchId): bool
    {
        global $DB;
        $batch = PluginAssignatureBatch::get($batchId);
        if ($batch === null || (string) $batch['status'] !== 'awaiting_remote') {
            throw new RuntimeException('Este termo não está aguardando assinatura por e-mail.');
        }
        try {
            $requests = PluginAssignatureBatch::requests($batchId);
            $term = self::term($batch, $requests);
            $expires = time() + self::LINK_DAYS * 86400;
            $result = self::call('create', [
                'token' => (string) $batch['remote_token'], 'expires_at' => $expires, 'term' => $term,
            ]);
            if (!empty($result['already_signed'])) {
                return false;
            }
            $link = self::signLink((string) $batch['remote_token']);
            self::mail([(string) $batch['signer_email']], self::copyFor($requests, [(string) $batch['signer_email']]), 'Assinatura do termo de entrega',
                self::layout('Termo aguardando sua assinatura',
                    '<p>Você recebeu um termo de entrega de ' . assignature_h($term['labels']['noun']) . ' para conferir e assinar.</p>'
                    . self::items($term['rows'], $term['labels'])
                    . '<p style="margin:24px 0;text-align:center"><a href="' . assignature_h($link) . '" style="background:#f18900;border-radius:6px;color:#ffffff;display:inline-block;font-weight:bold;padding:12px 24px;text-decoration:none">Conferir e assinar</a></p>'
                    . '<p style="color:#6b778c;font-size:13px">O link vale até ' . assignature_h(date('d/m/Y H:i', $expires)) . ' e só pode ser usado uma vez. Se você não esperava este e-mail, ignore esta mensagem.</p>'),
                "Termo de entrega #{$batchId} aguardando sua assinatura.\nConferir e assinar: {$link}\nO link vale até " . date('d/m/Y H:i', $expires) . '.');
            $DB->update(PluginAssignatureBatch::TABLE, [
                'remote_expires_at' => date('Y-m-d H:i:s', $expires),
                'remote_term_sha256' => hash('sha256', json_encode($term, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE)),
                'remote_error' => '',
            ], ['id' => $batchId]);
            return true;
        } catch (Throwable $e) {
            $DB->update(PluginAssignatureBatch::TABLE, ['remote_error' => mb_substr($e->getMessage(), 0, 500)], ['id' => $batchId]);
            throw $e;
        }
    }

    /** Tira o pedido do Drive. Falha aqui não impede cancelar: o link expira sozinho. */
    public static function remove(string $token): void
    {
        try {
            self::call('delete', ['tokens' => [$token]]);
        } catch (Throwable $e) {
            error_log('[Assignat-ure] Apps Script: ' . $e->getMessage());
        }
    }

    /** Busca assinaturas, conclui os termos, libera os vencidos e envia comprovantes. */
    public static function sync(): int
    {
        global $DB;
        $count = self::sendPendingReceipts();
        if (!self::configured()) {
            return $count;
        }
        $done = [];
        foreach ((array) (self::call('signed')['signed'] ?? []) as $row) {
            $token = is_array($row) ? (string) ($row['token'] ?? '') : '';
            if (!preg_match('/^[a-f0-9]{48}$/D', $token)) {
                continue;
            }
            $batch = $DB->request([
                'FROM' => PluginAssignatureBatch::TABLE, 'WHERE' => ['remote_token' => $token], 'LIMIT' => 1,
            ])->current();
            // Termo cancelado ou já concluído: só limpa o Drive.
            if (!is_array($batch) || (string) $batch['status'] !== 'awaiting_remote') {
                $done[] = $token;
                continue;
            }
            try {
                PluginAssignatureBatch::completeRemote($batch, $row);
                $done[] = $token;
                $count++;
            } catch (Throwable $e) {
                // Fica no Drive e aparece no termo até ser resolvido ou cancelado.
                $DB->update(PluginAssignatureBatch::TABLE, ['remote_error' => mb_substr($e->getMessage(), 0, 500)], ['id' => (int) $batch['id']]);
            }
        }
        if ($done !== []) {
            self::call('ack', ['tokens' => $done]);
        }
        foreach ($DB->request([
            'FROM' => PluginAssignatureBatch::TABLE,
            'WHERE' => ['status' => 'awaiting_remote', 'remote_expires_at' => ['<', assignature_now()]],
        ]) as $batch) {
            PluginAssignatureBatch::release((int) $batch['id']);
            self::remove((string) $batch['remote_token']);
            $count++;
        }
        return $count;
    }

    /** Comprovantes ainda não enviados (link por e-mail ou assinatura na tela), por até 7 dias. */
    private static function sendPendingReceipts(): int
    {
        global $DB;
        $count = 0;
        foreach ($DB->request([
            'FROM' => PluginAssignatureBatch::TABLE,
            'WHERE' => [
                'status' => 'done', 'remote_receipt_sent_at' => null,
                'OR' => ['signer_email' => ['!=', ''], 'receipt_recipients' => ['!=', '']],
                'completed_at' => ['>', date('Y-m-d H:i:s', time() - 7 * 86400)],
            ],
            'LIMIT' => 20,
        ]) as $batch) {
            try {
                self::sendReceipt($batch);
                $count++;
            } catch (Throwable $e) {
                $DB->update(PluginAssignatureBatch::TABLE, ['remote_error' => mb_substr('Comprovante não enviado: ' . $e->getMessage(), 0, 500)], ['id' => (int) $batch['id']]);
            }
        }
        return $count;
    }

    /** $only: envia só para esses e-mails, sem marcar o comprovante automático como enviado. */
    private static function sendReceipt(array $batch, ?array $only = null): void
    {
        global $DB;
        $batchId = (int) $batch['id'];
        $requests = PluginAssignatureBatch::requests($batchId);
        $signature = base64_decode((string) $batch['signature_png'], true);
        if ($signature === false) {
            throw new RuntimeException('Assinatura inválida.');
        }
        $term = PluginAssignatureBatch::termPdf($batch, $requests);
        $signedAt = PluginAssignatureBatch::formatDate((string) $batch['completed_at'], true);
        $hash = (string) $batch['remote_term_sha256'];
        $to = $only ?? array_values(array_unique(array_filter(array_merge(
            [(string) $batch['signer_email']], explode(',', (string) ($batch['receipt_recipients'] ?? ''))
        ))));
        if ($to === []) {
            throw new RuntimeException('Nenhum e-mail para enviar o termo.');
        }
        $cc = [];
        $creator = new User();
        if ($only === null && $creator->getFromDB((int) $batch['created_by_users_id'])) {
            $cc[] = trim((string) $creator->getDefaultEmail());
        }
        $cc = array_merge($cc, self::copyFor($requests, array_merge($to, $cc)));
        $cc = array_values(array_diff(array_filter($cc), $to));
        $fact = static fn (string $label, string $value): string => '<tr><td style="color:#6b778c;padding:3px 12px 3px 0;vertical-align:top">'
            . assignature_h($label) . '</td><td style="padding:3px 0">' . assignature_h($value) . '</td></tr>';
        self::mail($to, $cc,
            'Termo de entrega assinado',
            self::layout('Termo assinado',
                '<p>O termo de entrega foi assinado. A cópia completa está em anexo, em PDF.</p>'
                . '<table cellpadding="0" cellspacing="0" style="font-size:14px;margin:12px 0">'
                . $fact('Termo:', '#' . $batchId)
                . $fact('Assinado por:', (string) $batch['signer_name'])
                . ((string) $batch['signer_email'] !== '' ? $fact('E-mail do link:', (string) $batch['signer_email']) : '')
                . $fact('Data e hora:', $signedAt)
                . $fact('Técnico:', PluginAssignatureBatch::technicianName($batch))
                . '</table>'
                . self::items(PluginAssignatureBatch::termRows($requests), PluginAssignatureBatch::termLabels($requests))
                . '<p style="margin:16px 0 4px"><strong>Assinatura</strong></p>'
                . '<img src="cid:assinatura" alt="Assinatura" width="320" style="border:1px solid #dfe1e6;border-radius:6px;display:block;max-width:100%">'
                . '<p style="color:#6b778c;font-size:12px;overflow-wrap:anywhere">Código de verificação do termo (SHA-256): ' . assignature_h($hash) . '</p>'),
            "Termo de entrega #{$batchId} assinado por {$batch['signer_name']} em {$signedAt}.\nCódigo de verificação (SHA-256): {$hash}\nA cópia completa está no PDF em anexo.",
            ['content' => $term['content'], 'name' => 'termo-assinado-' . $batchId . '.pdf'],
            $signature);
        if ($only === null) {
            $DB->update(PluginAssignatureBatch::TABLE, [
                'remote_receipt_sent_at' => assignature_now(), 'remote_error' => '',
            ], ['id' => $batchId]);
        }
    }

    private static function items(array $rows, array $labels): string
    {
        $html = '<p style="margin:16px 0 4px"><strong>' . assignature_h(ucfirst($labels['noun'])) . '</strong></p><ul style="margin:0;padding-left:20px">';
        foreach ($rows as $row) {
            $html .= '<li>' . assignature_h($row['name']) . ' <span style="color:#6b778c">#' . assignature_h($row['code']) . '</span></li>';
        }
        return $html . '</ul>';
    }

    /** Padrão de e-mail da URE: caixa branca de 600px, faixa laranja e rodapé escuro. */
    private static function layout(string $title, string $content): string
    {
        return '<table width="100%" cellpadding="0" cellspacing="0" style="background:#ebeff2;font-family:Arial,sans-serif"><tr><td align="center" style="padding:24px 12px">'
            . '<table width="100%" cellpadding="0" cellspacing="0" style="background:#ffffff;border-radius:8px;color:#172b4d;font-size:14px;line-height:1.5;max-width:600px;text-align:left">'
            . '<tr><td style="border-bottom:4px solid #f18900;padding:20px 24px"><div style="color:#6b778c;font-size:11px;font-weight:bold">[URE] ASSIGNAT-URE</div><div style="font-size:20px;font-weight:bold">' . assignature_h($title) . '</div></td></tr>'
            . '<tr><td style="padding:20px 24px">' . $content . '</td></tr>'
            . '<tr><td style="background:#454d55;border-radius:0 0 8px 8px;color:#ffffff;font-size:12px;padding:12px 24px">Unidade Regional de Ensino de Jales</td></tr>'
            . '</table></td></tr></table>';
    }

    private static function mail(array $to, array $cc, string $subject, string $html, string $text,
        ?array $attachment = null, ?string $signature = null): void
    {
        global $CFG_GLPI;
        $from = trim((string) ($CFG_GLPI['from_email'] ?? '')) ?: trim((string) ($CFG_GLPI['admin_email'] ?? ''));
        if ($from === '') {
            throw new RuntimeException('Configure o e-mail remetente nas notificações do GLPI.');
        }
        $mailer = new GLPIMailer();
        $email = $mailer->getEmail();
        $email->from(new \Symfony\Component\Mime\Address($from, 'URE Assignat-ure'));
        $email->to(...$to);
        if ($cc !== []) {
            $email->cc(...$cc);
        }
        $email->subject('[URE Jales] ' . $subject);
        $email->html($html);
        $email->text($text);
        if ($attachment !== null) {
            $email->attach($attachment['content'], $attachment['name'], 'application/pdf');
        }
        if ($signature !== null) {
            $email->embed($signature, 'assinatura', 'image/png');
        }
        if (!$mailer->send()) {
            throw new RuntimeException('O e-mail não foi enviado: ' . (string) $mailer->getError());
        }
    }
}
