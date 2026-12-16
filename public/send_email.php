<?php

declare(strict_types=1);

use PHPMailer\PHPMailer\PHPMailer;
use PHPMailer\PHPMailer\Exception as MailerException;

// Evita vazar warnings/notices/paths do servidor na resposta JSON
ini_set('display_errors', '0');

header('Content-Type: application/json; charset=utf-8');
header('X-Content-Type-Options: nosniff');
header('Cache-Control: no-store, no-cache, must-revalidate, max-age=0');

/**
 * Responde em JSON e encerra a execução.
 */
function respondJson(int $statusCode, bool $success, string $message): void {
    http_response_code($statusCode);
    echo json_encode(['success' => $success, 'message' => $message], JSON_UNESCAPED_UNICODE);
    exit;
}

/**
 * Extrai e normaliza uma string de $_POST com limite de tamanho.
 */
function getPostString(string $key, int $maxLength = 255): string {
    if (!isset($_POST[$key]) || !is_string($_POST[$key])) {
        return '';
    }

    $value = str_replace("\0", '', trim($_POST[$key]));
    if (function_exists('mb_substr')) {
        return mb_substr($value, 0, $maxLength, 'UTF-8');
    }
    return substr($value, 0, $maxLength);
}

/**
 * Sanitiza texto para cabeçalhos de e-mail (remove quebras de linha e caracteres de controle).
 */
function sanitizeHeader(string $value): string {
    $clean = preg_replace('/[\r\n\x00-\x1F\x7F]+/', ' ', $value);
    return trim((string) $clean);
}

/**
 * Escapa texto para inserção segura em HTML (incluindo aspas simples e duplas).
 */
function escapeHtml(string $value): string {
    return htmlspecialchars($value, ENT_QUOTES | ENT_SUBSTITUTE, 'UTF-8');
}

/**
 * Valida Origin/Referer para mitigar CSRF e envios cross-site.
 */
function isAllowedOrigin(): bool {
    $allowedHosts = [
        'supremaanalitica.com.br',
        'www.supremaanalitica.com.br',
    ];

    if (!empty($_SERVER['HTTP_HOST']) && is_string($_SERVER['HTTP_HOST'])) {
        $currentHost = strtolower((string) preg_replace('/:\d+$/', '', $_SERVER['HTTP_HOST']));
        if ($currentHost !== '') {
            $allowedHosts[] = $currentHost;
        }
    }

    $origin = '';
    if (!empty($_SERVER['HTTP_ORIGIN']) && is_string($_SERVER['HTTP_ORIGIN'])) {
        $origin = $_SERVER['HTTP_ORIGIN'];
    } elseif (!empty($_SERVER['HTTP_REFERER']) && is_string($_SERVER['HTTP_REFERER'])) {
        $origin = $_SERVER['HTTP_REFERER'];
    }

    if ($origin === '') {
        return false;
    }

    $host = parse_url($origin, PHP_URL_HOST);
    if (!is_string($host) || $host === '') {
        return false;
    }

    return in_array(strtolower($host), $allowedHosts, true);
}

/**
 * Rate limit simples baseado em arquivo temporário (máx. 5 envios por IP a cada 10 minutos).
 */
function checkRateLimit(int $maxRequests = 5, int $windowSeconds = 600): bool {
    $ip = isset($_SERVER['REMOTE_ADDR']) && is_string($_SERVER['REMOTE_ADDR'])
        ? $_SERVER['REMOTE_ADDR']
        : 'unknown';

    $tmpDir = sys_get_temp_dir();
    if (!$tmpDir || !@is_writable($tmpDir)) {
        // Fail-open se a hospedagem restringir sys_get_temp_dir via open_basedir
        return true;
    }

    $file = rtrim($tmpDir, DIRECTORY_SEPARATOR) . DIRECTORY_SEPARATOR . 'suprema_rl_' . hash('sha256', $ip) . '.json';
    $fp = @fopen($file, 'c+');
    if ($fp === false) {
        return true;
    }

    $allowed = true;
    if (@flock($fp, LOCK_EX)) {
        $now = time();
        $contents = stream_get_contents($fp);
        $timestamps = is_string($contents) && $contents !== '' ? json_decode($contents, true) : [];
        if (!is_array($timestamps)) {
            $timestamps = [];
        }

        // Mantém apenas requisições dentro da janela de tempo
        $timestamps = array_values(array_filter($timestamps, static function ($ts) use ($now, $windowSeconds): bool {
            return is_int($ts) && ($now - $ts) < $windowSeconds;
        }));

        if (count($timestamps) >= $maxRequests) {
            $allowed = false;
        } else {
            $timestamps[] = $now;
            ftruncate($fp, 0);
            rewind($fp);
            fwrite($fp, (string) json_encode($timestamps));
        }

        @flock($fp, LOCK_UN);
    }

    fclose($fp);
    return $allowed;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    header('Allow: POST');
    respondJson(405, false, 'Método não permitido.');
}

if (!isAllowedOrigin()) {
    respondJson(403, false, 'Origem da solicitação não autorizada.');
}

if (!checkRateLimit(5, 600)) {
    respondJson(429, false, 'Muitas solicitações em pouco tempo. Aguarde alguns minutos e tente novamente.');
}

// --- Anti-Spam (Honeypot) Check ---
// Se o campo oculto 'website_check' estiver preenchido, é provável que seja um bot.
if (getPostString('website_check', 100) !== '') {
    respondJson(200, true, 'Orçamento solicitado com sucesso!');
}

// Inclui os arquivos necessários do PHPMailer
$autoloadPath = __DIR__ . '/vendor/autoload.php';
if (!is_readable($autoloadPath)) {
    error_log('Suprema send_email error: vendor/autoload.php not found.');
    respondJson(500, false, 'Não foi possível processar sua solicitação no momento. Tente novamente ou fale conosco pelo WhatsApp.');
}
require_once $autoloadPath;

// Carrega config.php preferencialmente fora da pasta pública (um nível acima), com fallback para __DIR__
$config = null;
foreach ([dirname(__DIR__) . '/config.php', __DIR__ . '/config.php'] as $candidatePath) {
    if (@is_readable($candidatePath)) {
        $loaded = require $candidatePath;
        if (is_array($loaded)) {
            $config = $loaded;
            break;
        }
    }
}

if (
    !is_array($config)
    || empty($config['smtp_host'])
    || empty($config['smtp_user'])
    || empty($config['smtp_pass'])
    || empty($config['smtp_port'])
) {
    error_log('Suprema send_email error: invalid or missing SMTP configuration.');
    respondJson(500, false, 'Não foi possível processar sua solicitação no momento. Tente novamente ou fale conosco pelo WhatsApp.');
}

try {
    // Coleta e validação dos dados
    $nomeRaw             = sanitizeHeader(getPostString('user_name', 120));
    $emailRaw            = sanitizeHeader(getPostString('user_email', 160));
    $telefoneRaw         = getPostString('telefone', 30);
    $cnpjRaw             = getPostString('cnpj', 25);
    $cidadeRaw           = getPostString('cidade_uf', 120);
    $analiseRaw          = getPostString('analise_opt', 40);
    $quantidadeRaw       = getPostString('quantidade', 40);
    $prazoEntregaRaw     = getPostString('prazo_entrega', 60);
    $utilizouServicosRaw = getPostString('utilizou_servicos', 60);
    $parametrosRaw       = getPostString('parametros_desejados', 2000);

    if ($nomeRaw === '' || $emailRaw === '' || $telefoneRaw === '') {
        throw new InvalidArgumentException('Preencha todos os campos obrigatórios.');
    }

    if (!filter_var($emailRaw, FILTER_VALIDATE_EMAIL) || preg_match('/[\r\n]/', $emailRaw)) {
        throw new InvalidArgumentException('Informe um endereço de e-mail válido.');
    }

    $telefoneDigits = (string) preg_replace('/\D/', '', $telefoneRaw);
    if (strlen($telefoneDigits) < 8 || strlen($telefoneDigits) > 15) {
        throw new InvalidArgumentException('Informe um telefone válido.');
    }

    $allowedAnalyses = ['agua', 'solo', 'cosmeticos', 'alimentos', 'outro'];
    if ($analiseRaw !== '' && !in_array($analiseRaw, $allowedAnalyses, true)) {
        throw new InvalidArgumentException('Tipo de análise inválido.');
    }

    // Valores escapados para o corpo HTML
    $nome             = escapeHtml($nomeRaw);
    $email            = escapeHtml($emailRaw);
    $telefone         = escapeHtml($telefoneRaw);
    $cnpj             = escapeHtml($cnpjRaw);
    $cidade           = escapeHtml($cidadeRaw);
    $quantidade       = escapeHtml($quantidadeRaw);
    $prazoEntrega     = escapeHtml($prazoEntregaRaw);
    $utilizouServicos = escapeHtml($utilizouServicosRaw);
    $parametros       = escapeHtml($parametrosRaw);

    $detalhesAnalise = '';
    $tituloAnaliseRaw = 'Outros Serviços';

    if ($analiseRaw === 'agua') {
        $tituloAnaliseRaw = 'Análise de Água';
        $tipoAgua         = escapeHtml(getPostString('tipo_agua', 80) ?: '-');
        $finalidadeAgua   = escapeHtml(getPostString('finalidade_agua', 120) ?: '-');

        $detalhesAnalise .= "<tr><td style='padding: 8px 0; border-bottom: 1px solid #eee;'><strong>Tipo de Água:</strong></td><td style='padding: 8px 0; border-bottom: 1px solid #eee;'>{$tipoAgua}</td></tr>";
        $detalhesAnalise .= "<tr><td style='padding: 8px 0; border-bottom: 1px solid #eee;'><strong>Finalidade:</strong></td><td style='padding: 8px 0; border-bottom: 1px solid #eee;'>{$finalidadeAgua}</td></tr>";
    } elseif ($analiseRaw === 'solo') {
        $tituloAnaliseRaw = 'Análise de Solo';
        $objetivoSolo     = escapeHtml(getPostString('objetivo_solo', 120) ?: '-');

        $detalhesAnalise .= "<tr><td style='padding: 8px 0; border-bottom: 1px solid #eee;'><strong>Objetivo:</strong></td><td style='padding: 8px 0; border-bottom: 1px solid #eee;'>{$objetivoSolo}</td></tr>";
    } elseif ($analiseRaw === 'cosmeticos') {
        $tituloAnaliseRaw = 'Análise de Cosméticos';
        $tipoCosmetico    = escapeHtml(getPostString('tipo_cosmetico', 80) ?: '-');

        $detalhesAnalise .= "<tr><td style='padding: 8px 0; border-bottom: 1px solid #eee;'><strong>Tipo:</strong></td><td style='padding: 8px 0; border-bottom: 1px solid #eee;'>{$tipoCosmetico}</td></tr>";
    } elseif ($analiseRaw === 'alimentos') {
        $tituloAnaliseRaw = 'Análise de Alimentos';
        $tipoAlimento     = escapeHtml(getPostString('tipo_alimento', 80) ?: '-');

        $detalhesAnalise .= "<tr><td style='padding: 8px 0; border-bottom: 1px solid #eee;'><strong>Tipo:</strong></td><td style='padding: 8px 0; border-bottom: 1px solid #eee;'>{$tipoAlimento}</td></tr>";
    }

    $tituloAnalise = escapeHtml($tituloAnaliseRaw);

    // Instancia o PHPMailer
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->Host       = (string) $config['smtp_host'];
    $mail->SMTPAuth   = true;
    $mail->Username   = (string) $config['smtp_user'];
    $mail->Password   = (string) $config['smtp_pass'];
    $mail->SMTPSecure = (string) ($config['smtp_secure'] ?? PHPMailer::ENCRYPTION_SMTPS);
    $mail->Port       = (int) $config['smtp_port'];
    $mail->CharSet    = 'UTF-8';

    // Remetente e destinatário
    $mail->setFrom('ti@supremaanalitica.com.br', 'Site Suprema Analítica');
    $mail->addReplyTo($emailRaw, $nomeRaw);
    $mail->addAddress('vendas2@supremaanalitica.com.br', 'Vendas Suprema');

    // Estilos CSS Inline para emails
    $primaryColor = '#182d70';
    $accentColor  = '#00d64f';
    $grayLight    = '#f8f9fa';
    $textColor    = '#333333';

    $mail->isHTML(true);
    $mail->Subject = sanitizeHeader("Novo Lead: {$tituloAnaliseRaw} - {$nomeRaw}");
    $mail->Body    = "
        <!DOCTYPE html>
        <html lang='pt-BR'>
        <head>
            <meta charset='UTF-8'>
            <title>Nova Solicitação de Orçamento</title>
        </head>
        <body style='margin: 0; padding: 0; font-family: Arial, sans-serif; background-color: #f4f4f4; color: {$textColor};'>
            <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='100%'>
                <tr>
                    <td style='padding: 20px 0 30px 0;' align='center'>
                        <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='600' style='background-color: #ffffff; border-radius: 8px; box-shadow: 0 4px 10px rgba(0,0,0,0.1); overflow: hidden;'>
                            <tr>
                                <td bgcolor='{$primaryColor}' style='padding: 30px 40px; text-align: center;'>
                                    <h1 style='margin: 0; font-size: 24px; color: #ffffff; text-transform: uppercase; letter-spacing: 1px;'>Nova Solicitação</h1>
                                    <p style='margin: 10px 0 0; color: {$accentColor}; font-size: 16px; font-weight: bold;'>{$tituloAnalise}</p>
                                </td>
                            </tr>
                            <tr>
                                <td style='padding: 40px 40px 20px 40px;'>
                                    <h3 style='border-left: 4px solid {$accentColor}; padding-left: 10px; color: {$primaryColor}; margin-top: 0;'>Dados do Cliente</h3>
                                    <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
                                        <tr>
                                            <td width='35%' style='padding: 8px 0; font-weight: bold; color: #666;'>Nome Completo:</td>
                                            <td style='padding: 8px 0;'>{$nome}</td>
                                        </tr>
                                        <tr>
                                            <td style='padding: 8px 0; font-weight: bold; color: #666;'>Empresa / CNPJ:</td>
                                            <td style='padding: 8px 0;'>{$cnpj}</td>
                                        </tr>
                                        <tr>
                                            <td style='padding: 8px 0; font-weight: bold; color: #666;'>Email:</td>
                                            <td style='padding: 8px 0;'><a href='mailto:{$email}' style='color: {$primaryColor}; text-decoration: none;'>{$email}</a></td>
                                        </tr>
                                        <tr>
                                            <td style='padding: 8px 0; font-weight: bold; color: #666;'>Telefone / WhatsApp:</td>
                                            <td style='padding: 8px 0;'><a href='https://wa.me/55{$telefoneDigits}' style='color: {$accentColor}; text-decoration: none; font-weight: bold;'>{$telefone} (Clique para Whats)</a></td>
                                        </tr>
                                        <tr>
                                            <td style='padding: 8px 0; font-weight: bold; color: #666;'>Localização:</td>
                                            <td style='padding: 8px 0;'>{$cidade}</td>
                                        </tr>
                                        <tr>
                                            <td style='padding: 8px 0; font-weight: bold; color: #666;'>Cliente Recorrente?</td>
                                            <td style='padding: 8px 0;'><span style='background-color: #eef2ff; color: {$primaryColor}; padding: 4px 8px; border-radius: 4px; font-size: 12px;'>{$utilizouServicos}</span></td>
                                        </tr>
                                    </table>
                                </td>
                            </tr>
                            <tr>
                                <td style='padding: 0 40px 40px 40px;'>
                                    <div style='background-color: {$grayLight}; border-radius: 8px; padding: 25px;'>
                                        <h3 style='border-left: 4px solid {$accentColor}; padding-left: 10px; color: {$primaryColor}; margin-top: 0;'>Detalhes do Orçamento</h3>
                                        <table role='presentation' border='0' cellpadding='0' cellspacing='0' width='100%' style='font-size: 14px;'>
                                            {$detalhesAnalise}
                                            <tr>
                                                <td width='40%' style='padding: 8px 0; border-bottom: 1px solid #eee;'><strong>Quantidade:</strong></td>
                                                <td style='padding: 8px 0; border-bottom: 1px solid #eee;'>{$quantidade}</td>
                                            </tr>
                                            <tr>
                                                <td style='padding: 8px 0; border-bottom: 1px solid #eee;'><strong>Prazo Desejado:</strong></td>
                                                <td style='padding: 8px 0; border-bottom: 1px solid #eee;'>{$prazoEntrega}</td>
                                            </tr>
                                        </table>
                                        <p style='margin-top: 20px; font-weight: bold; color: {$primaryColor};'>Observações / Parâmetros:</p>
                                        <div style='background-color: #ffffff; border: 1px solid #e0e0e0; padding: 15px; border-radius: 4px; color: #555; font-style: italic; white-space: pre-wrap;'>" . ($parametros === '' ? 'Nenhuma observação informada.' : $parametros) . "</div>
                                    </div>
                                </td>
                            </tr>
                            <tr>
                                <td bgcolor='{$primaryColor}' style='padding: 20px; text-align: center; color: #8898aa; font-size: 12px;'>
                                    <p style='margin: 0;'>Suprema Analítica &copy; " . date('Y') . "</p>
                                    <p style='margin: 5px 0 0;'>Email enviado automaticamente pelo site.</p>
                                </td>
                            </tr>
                        </table>
                    </td>
                </tr>
            </table>
        </body>
        </html>
    ";

    $mail->AltBody = "Nova Solicitação ({$tituloAnaliseRaw})\n"
        . "Nome: {$nomeRaw}\n"
        . "CNPJ: {$cnpjRaw}\n"
        . "Email: {$emailRaw}\n"
        . "Telefone: {$telefoneRaw}\n"
        . "Localização: {$cidadeRaw}\n"
        . "Cliente Recorrente: {$utilizouServicosRaw}\n"
        . "Quantidade: {$quantidadeRaw}\n"
        . "Prazo: {$prazoEntregaRaw}\n"
        . "Observações: " . ($parametrosRaw === '' ? 'Nenhuma observação informada.' : $parametrosRaw);

    $mail->send();
    respondJson(200, true, 'Orçamento solicitado com sucesso!');
} catch (InvalidArgumentException $e) {
    respondJson(400, false, $e->getMessage());
} catch (MailerException $e) {
    error_log('Suprema PHPMailer error: ' . $e->getMessage());
    respondJson(500, false, 'Não foi possível enviar sua solicitação no momento. Tente novamente ou fale conosco pelo WhatsApp.');
} catch (Throwable $e) {
    error_log('Suprema send_email unexpected error: ' . $e->getMessage());
    respondJson(500, false, 'Não foi possível enviar sua solicitação no momento. Tente novamente ou fale conosco pelo WhatsApp.');
}
