<?php
// index.php - Ultra-Lightweight Offline Windows Automation Hub Backend
declare(strict_types=1);

header("Access-Control-Allow-Origin: *");
header("Access-Control-Allow-Headers: Content-Type");
header("Access-Control-Allow-Methods: GET, POST, DELETE, OPTIONS");

if ($_SERVER['REQUEST_METHOD'] === 'OPTIONS') {
    http_response_code(204);
    exit;
}

$uri = parse_url($_SERVER['REQUEST_URI'] ?? '/', PHP_URL_PATH) ?: '/';
$method = $_SERVER['REQUEST_METHOD'] ?? 'GET';
$dbFile = __DIR__ . DIRECTORY_SEPARATOR . 'scripts.json';

// Serve static assets or frontend
if ($uri === '/' || $uri === '/index.html') {
    $indexFile = __DIR__ . DIRECTORY_SEPARATOR . 'index.html';
    if (file_exists($indexFile)) {
        header('Content-Type: text/html; charset=utf-8');
        readfile($indexFile);
        exit;
    }
} elseif (file_exists(__DIR__ . $uri) && !is_dir(__DIR__ . $uri)) {
    return false; // Let PHP CLI built-in server handle existing static files
}

/**
 * Retrieve scripts array from JSON database.
 */
function getScripts(string $file): array {
    if (!file_exists($file)) {
        return [];
    }
    $content = file_get_contents($file);
    if ($content === false || trim($content) === '') {
        return [];
    }
    $decoded = json_decode($content, true);
    return is_array($decoded) ? $decoded : [];
}

/**
 * Save scripts array to JSON database with pretty formatting.
 */
function saveScripts(string $file, array $data): bool {
    $json = json_encode(array_values($data), JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
    // Atomic write: write to temp file then rename to avoid corruption on crash
    $tmpFile = $file . '.' . bin2hex(random_bytes(4)) . '.tmp';
    if (file_put_contents($tmpFile, $json, LOCK_EX) === false) {
        @unlink($tmpFile);
        return false;
    }
    if (!rename($tmpFile, $file)) {
        @unlink($tmpFile);
        return false;
    }
    return true;
}

/**
 * Clean up Windows PowerShell CLIXML progress/error streams when stderr is redirected.
 */
function cleanPowerShellOutput(string $rawOutput): string {
    if (strpos($rawOutput, '#< CLIXML') === false) {
        return trim($rawOutput);
    }

    $errors = [];
    if (preg_match_all('/<S S="Error">([^<]+)<\/S>/', $rawOutput, $matches)) {
        foreach ($matches[1] as $m) {
            $decoded = html_entity_decode(str_replace(['_x000D_', '_x000A_'], ["\r", "\n"], $m));
            $trimmed = trim($decoded);
            if ($trimmed !== '') {
                $errors[] = $trimmed;
            }
        }
    }

    $lines = explode("\n", $rawOutput);
    $cleanLines = [];
    $inXml = false;
    foreach ($lines as $line) {
        $trimmed = trim($line);
        if (strpos($trimmed, '#< CLIXML') !== false) {
            $inXml = true;
            continue;
        }
        if ($inXml) {
            if (strpos($trimmed, '</Objs>') !== false) {
                $inXml = false;
            }
            continue;
        }
        if ($trimmed !== '') {
            $cleanLines[] = $trimmed;
        }
    }

    $combined = array_filter(array_merge($cleanLines, $errors));
    return trim(implode("\n", $combined));
}

/**
 * Encode command to UTF-16LE Base64 for PowerShell -EncodedCommand to eliminate quote issues.
 */
function encodePowerShell(string $psScript): string {
    $scriptWithPrefix = "\$ProgressPreference = 'SilentlyContinue';\n" . $psScript;
    return base64_encode(mb_convert_encoding($scriptWithPrefix, 'UTF-16LE', 'UTF-8'));
}

// 1. GET ALL CARDS
if ($uri === '/api/scripts' && $method === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(getScripts($dbFile));
    exit;
}

// 2. CREATE / EDIT A CARD
if ($uri === '/api/scripts' && $method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $rawInput = file_get_contents('php://input');
    $payload = json_decode($rawInput, true);

    if (!is_array($payload) || empty($payload['title'])) {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid card payload. Title is required.']);
        exit;
    }

    $scripts = getScripts($dbFile);
    $isUpdate = false;

    if (empty($payload['id'])) {
        $payload['id'] = 'act-' . bin2hex(random_bytes(4));
    } else {
        foreach ($scripts as &$s) {
            if ($s['id'] === $payload['id']) {
                $s = array_merge($s, $payload);
                $isUpdate = true;
                break;
            }
        }
        unset($s);
    }

    if (!$isUpdate) {
        $scripts[] = $payload;
    }

    saveScripts($dbFile, $scripts);
    echo json_encode(['success' => true, 'id' => $payload['id'], 'item' => $payload]);
    exit;
}

// 3. DELETE A CARD (POST only for safety)
$deleteId = null;
if (preg_match('#^/api/scripts/delete/([a-zA-Z0-9_-]+)$#', $uri, $matches) && $method === 'POST') {
    $deleteId = $matches[1];
} elseif (preg_match('#^/api/scripts/([a-zA-Z0-9_-]+)$#', $uri, $matches) && $method === 'DELETE') {
    $deleteId = $matches[1];
}

if ($deleteId !== null) {
    header('Content-Type: application/json; charset=utf-8');
    $scripts = getScripts($dbFile);
    $filtered = array_values(array_filter($scripts, fn($s) => ($s['id'] ?? '') !== $deleteId));
    saveScripts($dbFile, $filtered);
    echo json_encode(['success' => true, 'id' => $deleteId]);
    exit;
}

// 4. CHECK TOGGLE STATUS
if (preg_match('#^/api/status/([a-zA-Z0-9_-]+)$#', $uri, $matches) && $method === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    $scripts = getScripts($dbFile);
    $target = null;
    foreach ($scripts as $s) {
        if (($s['id'] ?? '') === $matches[1]) {
            $target = $s;
            break;
        }
    }

    if (!$target || empty($target['check_command'])) {
        echo json_encode(['active' => false]);
        exit;
    }

    $b64 = encodePowerShell((string)$target['check_command']);
    $cmd = "powershell.exe -NoProfile -ExecutionPolicy Bypass -EncodedCommand {$b64}";
    $output = [];
    $code = 0;
    exec($cmd . ' 2>&1', $output, $code);

    $rawResult = cleanPowerShellOutput(implode("\n", $output));
    $isActive = stripos($rawResult, 'True') !== false;

    echo json_encode(['active' => $isActive, 'output' => $rawResult, 'code' => $code]);
    exit;
}

// 5. EXECUTE SCRIPT ACTION OR TOGGLE
if (preg_match('#^/api/run/([a-zA-Z0-9_-]+)$#', $uri, $matches) && $method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $req = json_decode(file_get_contents('php://input'), true) ?? [];
    $scripts = getScripts($dbFile);
    $target = null;
    foreach ($scripts as $s) {
        if (($s['id'] ?? '') === $matches[1]) {
            $target = $s;
            break;
        }
    }

    if (!$target) {
        http_response_code(404);
        echo json_encode(['error' => 'Action not found']);
        exit;
    }

    $toRun = (string)($target['command'] ?? '');
    if (($target['type'] ?? 'button') === 'toggle') {
        $toRun = !empty($req['state']) ? (string)($target['on_command'] ?? '') : (string)($target['off_command'] ?? '');
    }

    if (trim($toRun) === '') {
        echo json_encode(['success' => false, 'code' => 1, 'output' => 'No command defined for this action.']);
        exit;
    }

    $elevated = !empty($target['elevated']);
    $interpreter = strtolower((string)($target['interpreter'] ?? 'powershell'));

    $output = [];
    $code = 0;
    $tempBat = null;
    $tempOutFile = null;

    if ($elevated) {
        // Elevated execution: write output to a temp file so we can read it back,
        // and use -EncodedCommand for the inner command to avoid all quoting issues.
        // Also detect UAC dismissal via try/catch on Start-Process.
        $tempOutFile = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'auto_hub_out_' . bin2hex(random_bytes(4)) . '.txt';

        if ($interpreter === 'cmd') {
            // Write CMD command to a temp .bat to avoid any quote injection
            $tempBat = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'auto_hub_' . bin2hex(random_bytes(4)) . '.bat';
            file_put_contents($tempBat, "@echo off\r\n" . $toRun . "\r\n");
            $innerScript = "\$ProgressPreference = 'SilentlyContinue'; cmd.exe /c \"{$tempBat}\"";
        } else {
            $innerScript = $toRun;
        }

        $innerB64 = encodePowerShell($innerScript);
        $outFileEscaped = str_replace("'", "''", $tempOutFile);
        // The launcher runs the inner command elevated, captures its output to a temp file,
        // and writes the exit code as the last line prefixed with EXIT_CODE:
        $launcherScript = <<<PS
\$ProgressPreference = 'SilentlyContinue'
\$outFile = '{$outFileEscaped}'
try {
    \$proc = Start-Process powershell.exe -ArgumentList '-NoProfile -ExecutionPolicy Bypass -EncodedCommand {$innerB64}' -Verb RunAs -Wait -PassThru -RedirectStandardOutput \$outFile 2>&1
    exit \$proc.ExitCode
} catch {
    'UAC_DENIED: ' + \$_.Exception.Message | Out-File -FilePath \$outFile -Encoding utf8
    exit 1223
}
PS;
        $launcherB64 = base64_encode(mb_convert_encoding($launcherScript, 'UTF-16LE', 'UTF-8'));
        $finalCmd = "powershell.exe -NoProfile -ExecutionPolicy Bypass -EncodedCommand {$launcherB64}";
    } elseif ($interpreter === 'powershell') {
        $b64 = encodePowerShell($toRun);
        $finalCmd = "powershell.exe -NoProfile -ExecutionPolicy Bypass -EncodedCommand {$b64}";
    } else {
        // Non-elevated CMD execution via temp .bat
        $tempBat = sys_get_temp_dir() . DIRECTORY_SEPARATOR . 'auto_hub_' . bin2hex(random_bytes(4)) . '.bat';
        file_put_contents($tempBat, "@echo off\r\n" . $toRun . "\r\n");
        $finalCmd = "cmd.exe /c \"{$tempBat}\"";
    }

    exec($finalCmd . ' 2>&1', $output, $code);

    // For elevated commands, read output from the temp file
    if ($tempOutFile !== null && file_exists($tempOutFile)) {
        $fileOutput = trim(file_get_contents($tempOutFile) ?: '');
        @unlink($tempOutFile);
        if ($fileOutput !== '') {
            $output = explode("\n", $fileOutput);
        }
    }

    if ($tempBat !== null && file_exists($tempBat)) {
        @unlink($tempBat);
    }

    // Detect UAC dismissal (exit code 1223 = ERROR_CANCELLED)
    if ($code === 1223) {
        echo json_encode([
            'success' => false,
            'code'    => $code,
            'output'  => 'Elevation was cancelled. The UAC prompt was dismissed or denied.'
        ]);
        exit;
    }

    $cleanOutput = cleanPowerShellOutput(implode("\n", $output));
    if ($cleanOutput === '') {
        $cleanOutput = ($code === 0) ? 'Command executed successfully.' : "Command exited with code {$code}.";
    }

    echo json_encode([
        'success' => $code === 0,
        'code'    => $code,
        'output'  => $cleanOutput
    ]);
    exit;
}

// 6. EXPORT CONFIG
if ($uri === '/api/export' && $method === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    header('Content-Disposition: attachment; filename="scripts-backup.json"');
    echo file_exists($dbFile) ? file_get_contents($dbFile) : '[]';
    exit;
}

// 7. IMPORT CONFIG (Supports replace and merge modes)
if ($uri === '/api/import' && $method === 'POST') {
    header('Content-Type: application/json; charset=utf-8');
    $rawInput = file_get_contents('php://input');
    $payload = json_decode($rawInput, true);

    $mode = $_GET['mode'] ?? 'replace';
    $incoming = [];

    if (is_array($payload)) {
        if (isset($payload['items']) && is_array($payload['items'])) {
            $mode = $payload['mode'] ?? $mode;
            $incoming = $payload['items'];
        } else {
            $incoming = $payload;
        }
    } else {
        http_response_code(400);
        echo json_encode(['error' => 'Invalid JSON payload. Expected a JSON array of cards.']);
        exit;
    }

    if ($mode === 'merge') {
        $existing = getScripts($dbFile);
        $map = [];
        foreach ($existing as $item) {
            if (!empty($item['id'])) {
                $map[$item['id']] = $item;
            }
        }
        foreach ($incoming as $item) {
            $id = !empty($item['id']) ? (string)$item['id'] : ('act-' . bin2hex(random_bytes(4)));
            $item['id'] = $id;
            $map[$id] = $item;
        }
        $final = array_values($map);
    } else {
        // Replace mode: assign IDs if missing
        foreach ($incoming as &$item) {
            if (empty($item['id'])) {
                $item['id'] = 'act-' . bin2hex(random_bytes(4));
            }
        }
        unset($item);
        $final = $incoming;
    }

    saveScripts($dbFile, $final);
    echo json_encode(['success' => true, 'count' => count($final), 'mode' => $mode]);
    exit;
}

http_response_code(404);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['error' => 'Endpoint not found']);
