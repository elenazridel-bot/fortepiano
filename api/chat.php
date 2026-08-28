<?php
declare(strict_types=1);

header('Content-Type: application/json; charset=utf-8');

// Разрешаем запросы только с нашего же домена (простая защита от вставки
// виджета на чужих сайтах). HTTP_ORIGIN/HTTP_REFERER могут отсутствовать
// у некоторых клиентов — тогда проверку просто пропускаем.
$host = $_SERVER['HTTP_HOST'] ?? '';
$origin = $_SERVER['HTTP_ORIGIN'] ?? ($_SERVER['HTTP_REFERER'] ?? '');
if ($origin !== '' && $host !== '' && strpos($origin, $host) === false) {
    http_response_code(403);
    echo json_encode(['error' => 'forbidden']);
    exit;
}

if (($_SERVER['REQUEST_METHOD'] ?? '') !== 'POST') {
    http_response_code(405);
    echo json_encode(['error' => 'method_not_allowed']);
    exit;
}

// Простая защита от спама: не больше 20 сообщений в час с одной сессии.
session_start();
$now = time();
$_SESSION['cw_hits'] = array_values(array_filter($_SESSION['cw_hits'] ?? [], static function ($t) use ($now) {
    return $t > $now - 3600;
}));
if (count($_SESSION['cw_hits']) >= 20) {
    http_response_code(429);
    echo json_encode([
        'error' => 'rate_limited',
        'reply' => 'Слишком много сообщений подряд. Попробуйте чуть позже или напишите в Telegram: https://t.me/fortepianozelenaridel',
    ]);
    exit;
}
$_SESSION['cw_hits'][] = $now;

$configPath = __DIR__ . '/config.php';
if (!is_file($configPath)) {
    http_response_code(500);
    echo json_encode(['error' => 'not_configured']);
    exit;
}
$config = require $configPath;
$apiKey = is_array($config) ? (string)($config['anthropic_api_key'] ?? '') : '';
if ($apiKey === '') {
    http_response_code(500);
    echo json_encode(['error' => 'not_configured']);
    exit;
}

$rawBody = file_get_contents('php://input');
$body = $rawBody !== false ? json_decode($rawBody, true) : null;
if (!is_array($body)) {
    http_response_code(400);
    echo json_encode(['error' => 'bad_request']);
    exit;
}

$message = trim((string)($body['message'] ?? ''));
if ($message === '') {
    http_response_code(400);
    echo json_encode(['error' => 'empty_message']);
    exit;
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
    http_response_code(502);
    echo json_encode(['error' => 'upstream_unreachable']);
    exit;
}

$data = json_decode($response, true);

if ($httpCode !== 200 || !is_array($data)) {
    http_response_code(502);
    echo json_encode(['error' => 'upstream_error']);
    exit;
}

$replyText = '';
foreach ($data['content'] ?? [] as $block) {
    if (is_array($block) && ($block['type'] ?? '') === 'text') {
        $replyText .= (string)$block['text'];
    }
}

if ($replyText === '') {
    http_response_code(502);
    echo json_encode(['error' => 'empty_reply']);
    exit;
}

echo json_encode(['reply' => $replyText], JSON_UNESCAPED_UNICODE);
