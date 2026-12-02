<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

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

// Шукаем .env у public/api, public і корані праекта
foreach ([__DIR__ . '/.env', dirname(__DIR__) . '/.env', dirname(__DIR__, 2) . '/.env'] as $envPath) {
    if (is_file($envPath)) {
        loadEnv($envPath);
        break;
    }
}

$host = (string) env('DB_HOST', '127.0.0.1');
$port = (string) env('DB_PORT', '5432');
$db   = (string) env('DB_NAME', 'geneology');
$user = (string) env('DB_USER', '');
$pass = (string) env('DB_PASSWORD', '');

if ($user === '' || $user === '{}') {
    $user = 'root';
}
if ($db === '') {
    $db = 'geneology';
}

$dsn = sprintf('pgsql:host=%s;port=%s;dbname=%s', $host, $port, $db);
$pdo = new PDO($dsn, $user, $pass, [
    PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
    PDO::ATTR_DEFAULT_FETCH_MODE => PDO::FETCH_ASSOC,
]);

$focalParam = $_GET['focal_ids'] ?? '';
$focalIds = array_values(array_filter(array_map('intval', explode(',', $focalParam))));

if ($focalIds === []) {
    $focalIds = $pdo->query('SELECT id FROM persons WHERE is_focal = true')->fetchAll(PDO::FETCH_COLUMN);
    $focalIds = array_map('intval', $focalIds);
}

$persons = $pdo->query('SELECT * FROM persons ORDER BY birth_year NULLS LAST, id')->fetchAll();
$marriages = $pdo->query('SELECT * FROM marriages ORDER BY marriage_year NULLS LAST, id')->fetchAll();

$nodes = [];
$edges = [];

foreach ($persons as $p) {
    $nameParts = array_filter([
        $p['last_name'],
        $p['first_name'],
        $p['patronymic'],
    ]);
    $label = implode(' ', $nameParts);
    if (!empty($p['maiden_name'])) {
        $label .= " ({$p['maiden_name']})";
    }

    $nodes[] = [
        'data' => [
            'id' => 'p_' . $p['id'],
            'personId' => (int) $p['id'],
            'label' => $label,
            'gender' => $p['gender'],
            'birthYear' => $p['birth_year'] !== null ? (int) $p['birth_year'] : null,
            'deathYear' => $p['death_year'] !== null ? (int) $p['death_year'] : null,
            'birthPlace' => $p['birth_place'],
            'deathPlace' => $p['death_place'],
            'isFocal' => in_array((int) $p['id'], $focalIds, true),
            'presumably' => filter_var($p['presumably'] ?? false, FILTER_VALIDATE_BOOLEAN),
            'notes' => $p['notes'],
            'scanLink' => $p['scan_link'],
            'entryNr' => $p['entry_nr'] ?? null,
        ],
    ];

    if (!empty($p['father_id'])) {
        $edges[] = [
            'data' => [
                'id' => "parent_{$p['father_id']}_{$p['id']}",
                'source' => 'p_' . $p['father_id'],
                'target' => 'p_' . $p['id'],
                'type' => 'parent',
            ],
        ];
    }

    if (!empty($p['mother_id'])) {
        $edges[] = [
            'data' => [
                'id' => "parent_{$p['mother_id']}_{$p['id']}",
                'source' => 'p_' . $p['mother_id'],
                'target' => 'p_' . $p['id'],
                'type' => 'parent',
            ],
        ];
    }
}

foreach ($marriages as $m) {
    $edges[] = [
        'data' => [
            'id' => 'm_' . $m['id'],
            'marriageId' => (int) $m['id'],
            'source' => 'p_' . $m['husband_id'],
            'target' => 'p_' . $m['wife_id'],
            'type' => 'marriage',
            'year' => $m['marriage_year'] !== null ? (int) $m['marriage_year'] : null,
            'divorceYear' => $m['divorce_year'] !== null ? (int) $m['divorce_year'] : null,
            'status' => $m['status'],
            'place' => $m['place'] ?? $m['registration_place'],
            'notes' => $m['notes'],
            'scanLink' => $m['scan_link'],
            'entryNr' => $m['entry_nr'] ?? null,
        ],
    ];
}

echo json_encode([
    'focalIds' => $focalIds,
    'nodes' => $nodes,
    'edges' => $edges,
], JSON_UNESCAPED_UNICODE | JSON_PRETTY_PRINT);