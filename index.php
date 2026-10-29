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

// Resolve persistent storage directory for SQLite database
// Uses %APPDATA%\WindowsAutomationHub\hub.sqlite if available, otherwise current directory
$dataDir = getenv('APPDATA') ?: '';
if (!empty($dataDir)) {
    $hubDataDir = $dataDir . DIRECTORY_SEPARATOR . 'WindowsAutomationHub';
    if (!is_dir($hubDataDir)) {
        @mkdir($hubDataDir, 0777, true);
    }
    $dbFile = $hubDataDir . DIRECTORY_SEPARATOR . 'hub.sqlite';
} else {
    $dbFile = __DIR__ . DIRECTORY_SEPARATOR . 'hub.sqlite';
}

$legacyJsonFile = __DIR__ . DIRECTORY_SEPARATOR . 'scripts.json';

/**
 * Get or initialize the PDO SQLite connection.
 */
function getDbConnection(string $dbPath, string $seedJsonPath): PDO {
    static $pdoInstance = null;
    if ($pdoInstance !== null) {
        return $pdoInstance;
    }

    $isNew = !file_exists($dbPath);
    $pdo = new PDO('sqlite:' . $dbPath);
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $pdo->setAttribute(PDO::ATTR_DEFAULT_FETCH_MODE, PDO::FETCH_ASSOC);

    // Enable WAL mode for high performance and concurrency
    $pdo->exec('PRAGMA journal_mode = WAL;');
    $pdo->exec('PRAGMA foreign_keys = ON;');

    // Create table if not exists
    $pdo->exec('CREATE TABLE IF NOT EXISTS scripts (
        id TEXT PRIMARY KEY,
        title TEXT NOT NULL,
        description TEXT,
        category TEXT,
        type TEXT DEFAULT "button",
        interpreter TEXT DEFAULT "powershell",
        command TEXT,
        check_command TEXT,
        on_command TEXT,
        off_command TEXT,
        elevated INTEGER DEFAULT 0,
        sort_order INTEGER DEFAULT 0
    );');

    // If new DB or empty table, seed from existing scripts.json
    $count = (int)$pdo->query('SELECT COUNT(*) FROM scripts')->fetchColumn();
    if ($count === 0 && file_exists($seedJsonPath)) {
        $raw = file_get_contents($seedJsonPath);
        if ($raw !== false && trim($raw) !== '') {
            $items = json_decode($raw, true);
            if (is_array($items)) {
                $stmt = $pdo->prepare('INSERT INTO scripts (
                    id, title, description, category, type, interpreter,
                    command, check_command, on_command, off_command, elevated, sort_order
                ) VALUES (
                    :id, :title, :description, :category, :type, :interpreter,
                    :command, :check_command, :on_command, :off_command, :elevated, :sort_order
                )');

                $order = 0;
                foreach ($items as $item) {
                    if (empty($item['title'])) continue;
                    $stmt->execute([
                        ':id'            => !empty($item['id']) ? (string)$item['id'] : ('act-' . bin2hex(random_bytes(4))),
                        ':title'         => (string)$item['title'],
                        ':description'   => (string)($item['description'] ?? ''),
                        ':category'      => (string)($item['category'] ?? 'General'),
                        ':type'          => (string)($item['type'] ?? 'button'),
                        ':interpreter'   => (string)($item['interpreter'] ?? 'powershell'),
                        ':command'       => (string)($item['command'] ?? ''),
                        ':check_command' => (string)($item['check_command'] ?? ''),
                        ':on_command'    => (string)($item['on_command'] ?? ''),
                        ':off_command'   => (string)($item['off_command'] ?? ''),
                        ':elevated'      => !empty($item['elevated']) ? 1 : 0,
                        ':sort_order'    => $order++
                    ]);
                }
            }
        }
    }

    $pdoInstance = $pdo;
    return $pdoInstance;
}

/**
 * Format database row into standard API format.
 */
function formatScriptRow(array $row): array {
    return [
        'id'            => (string)$row['id'],
        'title'         => (string)$row['title'],
        'description'   => (string)($row['description'] ?? ''),
        'category'      => (string)($row['category'] ?? 'General'),
        'type'          => (string)($row['type'] ?? 'button'),
        'interpreter'   => (string)($row['interpreter'] ?? 'powershell'),
        'command'       => (string)($row['command'] ?? ''),
        'check_command' => (string)($row['check_command'] ?? ''),
        'on_command'    => (string)($row['on_command'] ?? ''),
        'off_command'   => (string)($row['off_command'] ?? ''),
        'elevated'      => !empty($row['elevated']),
    ];
}

/**
 * Retrieve all scripts as array.
 */
function getScriptsFromDb(PDO $pdo): array {
    $stmt = $pdo->query('SELECT * FROM scripts ORDER BY sort_order ASC, rowid ASC');
    $rows = $stmt->fetchAll();
    return array_map('formatScriptRow', $rows);
}

/**
 * Retrieve single script by ID.
 */
function getScriptById(PDO $pdo, string $id): ?array {
    $stmt = $pdo->prepare('SELECT * FROM scripts WHERE id = :id LIMIT 1');
    $stmt->execute([':id' => $id]);
    $row = $stmt->fetch();
    return $row ? formatScriptRow($row) : null;
}

/**
 * Save or update a script in the database.
 */
function saveScriptToDb(PDO $pdo, array $item): string {
    $id = !empty($item['id']) ? (string)$item['id'] : ('act-' . bin2hex(random_bytes(4)));
    
    // Check if exists
    $existing = getScriptById($pdo, $id);
    if ($existing !== null) {
        $stmt = $pdo->prepare('UPDATE scripts SET
            title = :title,
            description = :description,
            category = :category,
            type = :type,
            interpreter = :interpreter,
            command = :command,
            check_command = :check_command,
            on_command = :on_command,
            off_command = :off_command,
            elevated = :elevated
            WHERE id = :id');
    } else {
        $maxOrder = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM scripts')->fetchColumn();
        $stmt = $pdo->prepare('INSERT INTO scripts (
            id, title, description, category, type, interpreter,
            command, check_command, on_command, off_command, elevated, sort_order
        ) VALUES (
            :id, :title, :description, :category, :type, :interpreter,
            :command, :check_command, :on_command, :off_command, :elevated, :sort_order
        )');
        $stmt->bindValue(':sort_order', $maxOrder + 1, PDO::PARAM_INT);
    }

    $stmt->bindValue(':id', $id);
    $stmt->bindValue(':title', (string)($item['title'] ?? ''));
    $stmt->bindValue(':description', (string)($item['description'] ?? ''));
    $stmt->bindValue(':category', (string)($item['category'] ?? 'General'));
    $stmt->bindValue(':type', (string)($item['type'] ?? 'button'));
    $stmt->bindValue(':interpreter', (string)($item['interpreter'] ?? 'powershell'));
    $stmt->bindValue(':command', (string)($item['command'] ?? ''));
    $stmt->bindValue(':check_command', (string)($item['check_command'] ?? ''));
    $stmt->bindValue(':on_command', (string)($item['on_command'] ?? ''));
    $stmt->bindValue(':off_command', (string)($item['off_command'] ?? ''));
    $stmt->bindValue(':elevated', !empty($item['elevated']) ? 1 : 0, PDO::PARAM_INT);
    $stmt->execute();

    return $id;
}

/**
 * Delete a script by ID.
 */
function deleteScriptFromDb(PDO $pdo, string $id): bool {
    $stmt = $pdo->prepare('DELETE FROM scripts WHERE id = :id');
    return $stmt->execute([':id' => $id]);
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

$pdo = getDbConnection($dbFile, $legacyJsonFile);

// 1. GET ALL CARDS
if ($uri === '/api/scripts' && $method === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    echo json_encode(getScriptsFromDb($pdo));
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

    $savedId = saveScriptToDb($pdo, $payload);
    $savedItem = getScriptById($pdo, $savedId);

    echo json_encode(['success' => true, 'id' => $savedId, 'item' => $savedItem]);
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
    deleteScriptFromDb($pdo, $deleteId);
    echo json_encode(['success' => true, 'id' => $deleteId]);
    exit;
}

// 4. CHECK TOGGLE STATUS
if (preg_match('#^/api/status/([a-zA-Z0-9_-]+)$#', $uri, $matches) && $method === 'GET') {
    header('Content-Type: application/json; charset=utf-8');
    $target = getScriptById($pdo, $matches[1]);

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
    $target = getScriptById($pdo, $matches[1]);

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
    $allScripts = getScriptsFromDb($pdo);
    echo json_encode($allScripts, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES);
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

    $pdo->beginTransaction();
    try {
        if ($mode === 'replace') {
            $pdo->exec('DELETE FROM scripts');
        }

        $order = (int)$pdo->query('SELECT COALESCE(MAX(sort_order), 0) FROM scripts')->fetchColumn();
        foreach ($incoming as $item) {
            if (empty($item['title'])) continue;
            saveScriptToDb($pdo, $item);
        }
        $pdo->commit();

        $allScripts = getScriptsFromDb($pdo);
        echo json_encode(['success' => true, 'count' => count($allScripts), 'mode' => $mode]);
    } catch (\Throwable $e) {
        if ($pdo->inTransaction()) {
            $pdo->rollBack();
        }
        http_response_code(500);
        echo json_encode(['error' => 'Failed to import scripts: ' . $e->getMessage()]);
    }
    exit;
}

http_response_code(404);
header('Content-Type: application/json; charset=utf-8');
echo json_encode(['error' => 'Endpoint not found']);
