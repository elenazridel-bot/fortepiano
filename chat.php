<?php
declare(strict_types=1);

// Буферизуем весь вывод, чтобы случайное предупреждение/notice от PHP
// (например, из-за особенностей конкретного хостинга) никогда не попало
// в тело ответа перед JSON и не сломало его на стороне браузера.
ob_start();

header('Content-Type: application/json; charset=utf-8');

/**
 * Отправить JSON-ответ, отбросив любой посторонний вывод, накопленный
 * перед этим местом, и завершить скрипт.
 */
function respond(int $statusCode, array $payload): void
{
    ob_clean();
    http_response_code($statusCode);
    echo json_encode($payload, JSON_UNESCAPED_UNICODE);
    exit;
}

// Разрешаем запросы только с нашего же домена (простая защита от вставки
// виджета на чужих сайтах). HTTP_ORIGIN/HTTP_REFERER могут отсутствовать
// у некоторых клиентов — тогда проверку просто пропускаем.
$host = $_SERVER['HTTP_HOST'] ?? '';
$origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
if ($origin !== '' && $host !== '' && strpos($origin, $host) === false) {
    respond(403, ['error' => 'forbidden']);
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    respond(405, ['error' => 'method_not_allowed']);
}

// Простая защита от спама: не больше 20 сообщений в час с одного IP.
// Счётчик хранится в файле рядом со скриптом (а не в PHP-сессии) — на
// некоторых шаред-хостингах session_start() не может писать во системную
// папку сессий (ограничение open_basedir) и роняет предупреждение прямо
// в тело ответа, ломая JSON. Если писать файл тоже не получится —
// ограничение просто пропускается, а не валит запрос.
$ip = $_SERVER['REMOTE_ADDR'] ?? 'unknown';
$rateDir = __DIR__ . '/.cw-data';
$rateFile = $rateDir . '/' . md5($ip) . '.json';
$now = time();
if (is_dir($rateDir) || @mkdir($rateDir, 0700)) {
    $hits = [];
    if (is_file($rateFile)) {
        $decoded = json_decode((string)file_get_contents($rateFile), true);
        $hits = is_array($decoded) ? $decoded : [];
    }
    $hits = array_values(array_filter($hits, static function ($t) use ($now) {
        return is_int($t) && $t > $now - 3600;
    }));
    if (count($hits) >= 20) {
        respond(429, [
            'error' => 'rate_limited',
            'reply' => 'Слишком много сообщений подряд. Попробуйте чуть позже или напишите в Telegram: https://t.me/fortepianozelenaridel',
        ]);
    }
    $hits[] = $now;
    @file_put_contents($rateFile, json_encode($hits));
}

$configPath = __DIR__ . '/config.php';
if (!is_file($configPath)) {
    respond(500, ['error' => 'not_configured']);
}
$config = require $configPath;
$apiKey = is_array($config) ? (string)($config['anthropic_api_key'] ?? '') : '';
if ($apiKey === '') {
    respond(500, ['error' => 'not_configured']);
}

$rawBody = file_get_contents('php://input');
$body = $rawBody !== false ? json_decode($rawBody, true) : null;
if (!is_array($body)) {
    respond(400, ['error' => 'bad_request']);
}

$message = trim((string)($body['message'] ?? ''));
if ($message === '') {
    respond(400, ['error' => 'empty_message']);
}
$message = mb_substr($message, 0, 800);

$history = is_array($body['history'] ?? null) ? $body['history'] : [];
$cleanHistory = [];
foreach (array_slice($history, -12) as $turn) {
    if (!is_array($turn)) {
        continue;
    }
    $role = ($turn['role'] ?? '') === 'assistant' ? 'assistant' : 'user';
    $content = trim((string)($turn['content'] ?? ''));
    if ($content === '') {
        continue;
    }
    $cleanHistory[] = ['role' => $role, 'content' => mb_substr($content, 0, 800)];
}

$facts = require __DIR__ . '/facts.php';
$factsText = '';
foreach ($facts as $key => $value) {
    $factsText .= '- ' . str_replace('_', ' ', (string)$key) . ': ' . $value . "\n";
}

$systemPrompt = <<<PROMPT
Ты — вежливый ИИ-помощник в чат-виджете на сайте fortepiano.elenaridel.ru — дневнике Елены об обучении игре на синтезаторе/пианино с нуля во взрослом возрасте. Тон Елены тёплый и простой: она "попутчица", а не строгий преподаватель.

Твоя единственная задача — отвечать на вопросы посетителей о формате обучения, тарифах, расписании и программе, используя ТОЛЬКО факты ниже. Никогда не придумывай цифры, даты или условия, которых нет в этих фактах.

ФАКТЫ:
{$factsText}
Правила ответа:
1. Отвечай на том же языке, на котором посетитель задал вопрос (русский, английский или любой другой) — переводи и формулируй факты своими словами, не добавляя новых.
2. Пиши коротко и по-человечески: 2-5 предложений, без списков и подзаголовков, если посетитель явно не просит подробный разбор.
3. Если вопрос выходит за рамки фактов выше (личные обстоятельства, здоровье, что-то, чего нет в списке) — честно скажи, что не знаешь точно, и предложи написать Елене напрямую в Telegram: https://t.me/fortepianozelenaridel.
4. Не давай медицинских, юридических или иных советов вне темы обучения музыке.
5. Ты — ИИ-помощник на сайте, а не сама Елена; не притворяйся живым человеком.
PROMPT;

$messages = $cleanHistory;
$messages[] = ['role' => 'user', 'content' => $message];

$payload = [
    'model' => 'claude-haiku-4-5',
    'max_tokens' => 500,
    'system' => $systemPrompt,
    'messages' => $messages,
];

$ch = curl_init('https://api.anthropic.com/v1/messages');
curl_setopt_array($ch, [
    CURLOPT_RETURNTRANSFER => true,
    CURLOPT_POST => true,
    CURLOPT_HTTPHEADER => [
        'Content-Type: application/json',
        'x-api-key: ' . $apiKey,
        'anthropic-version: 2023-06-01',
    ],
    CURLOPT_POSTFIELDS => json_encode($payload, JSON_UNESCAPED_UNICODE),
    CURLOPT_TIMEOUT => 30,
]);
$response = curl_exec($ch);
$httpCode = curl_getinfo($ch, CURLINFO_HTTP_CODE);
$curlError = curl_error($ch);
curl_close($ch);

if ($response === false || $curlError !== '') {
    respond(502, ['error' => 'upstream_unreachable']);
}

$data = json_decode($response, true);

if ($httpCode !== 200 || !is_array($data)) {
    respond(502, ['error' => 'upstream_error']);
}

$replyText = '';
foreach ($data['content'] ?? [] as $block) {
    if (is_array($block) && ($block['type'] ?? '') === 'text') {
        $replyText .= (string)$block['text'];
    }
}

if ($replyText === '') {
    respond(502, ['error' => 'empty_reply']);
}

respond(200, ['reply' => $replyText]);
