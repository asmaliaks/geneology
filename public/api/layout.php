<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

try {
    function loadEnv(string $path): void
    {
        if (!is_file($path) || !is_readable($path)) {
            return;
        }

        $lines = file($path, FILE_IGNORE_NEW_LINES | FILE_SKIP_EMPTY_LINES);
        foreach ($lines as $line) {
            $line = trim($line);
            if ($line === '' || str_starts_with($line, '#') || !str_contains($line, '=')) {
                continue;
            }

            [$name, $value] = explode('=', $line, 2);
            $name = trim($name);
            $value = trim($value, " \t\n\r\0\x0B\"'");

            $_ENV[$name] = $value;
            $_SERVER[$name] = $value;
            putenv("$name=$value");
        }
    }

    function env(string $key, mixed $default = null): mixed
    {
        if (array_key_exists($key, $_ENV)) {
            return $_ENV[$key];
        }
        if (array_key_exists($key, $_SERVER)) {
            return $_SERVER[$key];
        }
        $val = getenv($key);
        return $val !== false ? $val : $default;
    }
    foreach ([__DIR__ . '/.env', dirname(__DIR__) . '/.env', dirname(__DIR__, 2) . '/.env'] as $envPath) {
        if (is_file($envPath)) {
            loadEnv($envPath);
            break;
        }
    }

    $method = $_SERVER['REQUEST_METHOD'];
    if ($method !== 'GET' && $method !== 'POST') {
        http_response_code(405);
        header('Allow: GET, POST');
        echo json_encode(['error' => 'Method not allowed'], JSON_UNESCAPED_UNICODE);
        exit;
    }

    $request = null;
    if ($method === 'POST') {
        try {
            $request = json_decode(file_get_contents('php://input'), true, 512, JSON_THROW_ON_ERROR);
        } catch (JsonException $exception) {
            throw new InvalidArgumentException('Некарэктны JSON');
        }
        if (!is_array($request)) {
            throw new InvalidArgumentException('Некарэктны JSON');
        }

        $adminPass = env('ADMIN_PASS');
        if (!is_string($adminPass) || $adminPass === '') {
            http_response_code(500);
            echo json_encode(['error' => 'Пароль адміністратара не наладжаны'], JSON_UNESCAPED_UNICODE);
            exit;
        }
        if (!isset($request['password']) || !is_string($request['password']) || !hash_equals($adminPass, $request['password'])) {
            http_response_code(401);
            echo json_encode(['error' => 'Пароль не супадае'], JSON_UNESCAPED_UNICODE);
            exit;
        }
    }

    $host = env('DB_HOST', '127.0.0.1');
    $port = env('DB_PORT', '5432');
    $db   = env('DB_NAME', '');
    $user = env('DB_USER', '');
    $pass = env('DB_PASSWORD', '');
    $pdo = new PDO(sprintf('pgsql:host=%s;port=%s;dbname=geneology', $host, $port), "$user", "$pass", [
        PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
    ]);

    $pdo->exec(
        'CREATE TABLE IF NOT EXISTS graph_layouts (
            id SMALLINT PRIMARY KEY CHECK (id = 1),
            layout JSONB NOT NULL,
            updated_at TIMESTAMPTZ NOT NULL DEFAULT CURRENT_TIMESTAMP
        )'
    );

    if ($method === 'GET') {
        $layout = $pdo->query('SELECT layout FROM graph_layouts WHERE id = 1')->fetchColumn();
        echo json_encode([
            'layout' => $layout === false ? null : json_decode($layout, true, 512, JSON_THROW_ON_ERROR),
        ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);
        exit;
    }

    if (!is_array($request['positions'] ?? null) || $request['positions'] === []) {
        throw new InvalidArgumentException('Некарэктны спіс каардынат');
    }

    $positions = [];
    foreach ($request['positions'] as $id => $position) {
        if (!preg_match('/^p_[1-9]\d*$/', (string) $id)
            || !is_array($position)
            || !isset($position['x'], $position['y'])
            || !is_numeric($position['x'])
            || !is_numeric($position['y'])
            || !is_finite((float) $position['x'])
            || !is_finite((float) $position['y'])) {
            throw new InvalidArgumentException('Некарэктныя каардынаты вузла');
        }

        $positions[$id] = ['x' => (float) $position['x'], 'y' => (float) $position['y']];
    }

    $zoom = $request['zoom'] ?? null;
    $pan = $request['pan'] ?? null;
    if (!is_numeric($zoom) || !is_finite((float) $zoom) || (float) $zoom < 0.15 || (float) $zoom > 4
        || !is_array($pan)
        || !isset($pan['x'], $pan['y'])
        || !is_numeric($pan['x'])
        || !is_numeric($pan['y'])
        || !is_finite((float) $pan['x'])
        || !is_finite((float) $pan['y'])) {
        throw new InvalidArgumentException('Некарэктнае размяшчэнне графа');
    }

    $layout = json_encode([
        'positions' => $positions,
        'zoom' => (float) $zoom,
        'pan' => ['x' => (float) $pan['x'], 'y' => (float) $pan['y']],
    ], JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR);

    $statement = $pdo->prepare(
        'INSERT INTO graph_layouts (id, layout)
         VALUES (1, CAST(:layout AS JSONB))
         ON CONFLICT (id) DO UPDATE
         SET layout = EXCLUDED.layout, updated_at = CURRENT_TIMESTAMP'
    );
    $statement->execute(['layout' => $layout]);

    echo json_encode(['saved' => true], JSON_UNESCAPED_UNICODE);
} catch (InvalidArgumentException $exception) {
    http_response_code(400);
    echo json_encode(['error' => $exception->getMessage()], JSON_UNESCAPED_UNICODE);
} catch (Throwable $exception) {
    http_response_code(500);
    echo json_encode(['error' => 'Не ўдалося апрацаваць размяшчэнне графа'], JSON_UNESCAPED_UNICODE);
}
