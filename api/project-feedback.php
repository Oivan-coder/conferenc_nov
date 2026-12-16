<?php
declare(strict_types=1);
// Server-side only. No database or credentials in the public repository.
header('Content-Type: application/json; charset=utf-8');
header('Cache-Control: no-store');
header('X-Content-Type-Options: nosniff');

function reply(int $status, array $data): void {
    http_response_code($status);
    echo json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
    exit;
}
function fail(int $status, string $message): void { reply($status, ['ok'=>false,'message'=>$message]); }
function field(array $data, string $name, int $max, bool $required=false): string {
    $value = $data[$name] ?? '';
    if (!is_string($value) || !preg_match('//u', $value)) fail(422, 'Некорректное поле формы.');
    $value = trim($value);
    $length = function_exists('mb_strlen') ? mb_strlen($value,'UTF-8') : preg_match_all('/./us',$value);
    if ($length > $max || ($required && $value === '')) fail(422, 'Заполните обязательные поля и проверьте длину текста.');
    return $value;
}
function option(array $data, string $name, array $options): int {
    $value = $data[$name] ?? null;
    if (!is_string($value) || !preg_match('/^(0|[1-9][0-9]?)$/D', $value) || !array_key_exists((int)$value,$options)) {
        fail(422, 'Выберите допустимый вариант ответа.');
    }
    return (int)$value;
}
function b64url(string $s): string {return rtrim(strtr(base64_encode($s), '+/', '-_'), '=');}
function postGoogle(string $url, string $body, array $headers): array {
    $ch = curl_init($url);
    if ($ch === false) throw new RuntimeException('curl init');
    curl_setopt_array($ch,[CURLOPT_POST=>true,CURLOPT_POSTFIELDS=>$body,CURLOPT_HTTPHEADER=>$headers,
        CURLOPT_RETURNTRANSFER=>true,CURLOPT_CONNECTTIMEOUT=>8,CURLOPT_TIMEOUT=>20,CURLOPT_FOLLOWLOCATION=>false,
        CURLOPT_SSL_VERIFYPEER=>true,CURLOPT_SSL_VERIFYHOST=>2]);
    $raw = curl_exec($ch);
    $status = (int)curl_getinfo($ch,CURLINFO_HTTP_CODE);
    curl_close($ch);
    if (!is_string($raw) || $status < 200 || $status >= 300) throw new RuntimeException('Google HTTP '.$status);
    $decoded=json_decode($raw,true);
    if (!is_array($decoded)) throw new RuntimeException('Google response');
    return $decoded;
}
function privateFile(string $path): array {
    $resolved=realpath($path);
    $root=realpath((string)($_SERVER['DOCUMENT_ROOT'] ?? ''));
    if ($resolved===false || $root===false || $resolved===$root || strpos($resolved,$root.DIRECTORY_SEPARATOR)===0 || !is_readable($resolved)) {
        throw new RuntimeException('Private config missing or exposed');
    }
    $data=json_decode((string)file_get_contents($resolved),true);
    if (!is_array($data)) throw new RuntimeException('Private config invalid');
    return $data;
}
if (($_SERVER['REQUEST_METHOD'] ?? '')!=='POST') {header('Allow: POST');fail(405,'Используйте форму на сайте.');}
if (!in_array($_SERVER['HTTP_ORIGIN'] ?? '', ['https://rclsmo.ru','https://www.rclsmo.ru'], true)) fail(403,'Недопустимый источник запроса.');
if (strtolower(trim(explode(';',$_SERVER['CONTENT_TYPE'] ?? '')[0]))!=='application/json') fail(415,'Недопустимый формат запроса.');
if ((int)($_SERVER['CONTENT_LENGTH'] ?? 0)>65536) fail(413,'Слишком большой запрос.');
$raw=file_get_contents('php://input',false,null,0,65537);
if (!is_string($raw) || strlen($raw)>65536) fail(413,'Слишком большой запрос.');
$data=json_decode($raw,true);
if (!is_array($data)) fail(400,'Не удалось прочитать форму.');
if (field($data,'website',200)!=='') fail(422,'Запрос отклонён.');
if (($data['ack'] ?? '')!=='1') fail(422,'Подтвердите отсутствие персональных данных.');
$schema=json_decode((string)file_get_contents(dirname(__DIR__).'/project-feedback/schema.json'),true);
if (!is_array($schema)) fail(503,'Форма временно недоступна.');
$ri=option($data,'role',$schema['roles']);
$role=$schema['roles'][$ri];
$ti=option($data,'topic',$role['topics']);
$si=option($data,'severity',$schema['severity']);
$roleLabel=$role['label'];
if ($roleLabel==='Другое') $roleLabel.=': '.field($data,'roleOther',150,true);
$topic=$role['topics'][$ti];
if ($topic==='Другое') $topic.=': '.field($data,'topicOther',200,true);
$org=field($data,'org',200);
$contact=field($data,'contact',200);
$description=field($data,'description',4000,true);
// Basic browser throttle; production hosting should additionally limit requests by IP.
session_name('rclsmo_project_feedback');
session_set_cookie_params(['lifetime'=>0,'path'=>'/api/project-feedback.php','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
if (!session_start()) fail(503,'Форма временно недоступна.');
if (time()-(int)($_SESSION['last_attempt'] ?? 0)<15) {session_write_close();fail(429,'Подождите немного перед повторной отправкой.');}
$_SESSION['last_attempt']=time();
session_write_close();
try {
    $configPath=getenv('RCLSMO_FEEDBACK_CONFIG') ?: dirname((string)$_SERVER['DOCUMENT_ROOT']).'/private/feedback/rclsmo-feedback.json';
    $cfg=privateFile($configPath);
    // Disabled until operator has approved data handling and completed hosting setup.
    if (($cfg['enabled'] ?? false)!==true) fail(503,'Приём обращений пока не открыт.');
    $keyPath=(string)($cfg['service_account_file'] ?? '');
    if ($keyPath==='') throw new RuntimeException('Service account path missing');
    if ($keyPath[0] !== '/') $keyPath=dirname($configPath).'/'.$keyPath;
    $key=privateFile($keyPath);
    $spreadsheet=(string)($cfg['spreadsheet_id'] ?? '');
    $tab=(string)($cfg['sheet_name'] ?? 'Обратная связь — сайт');
    if (!preg_match('/^[A-Za-z0-9_-]+$/D',$spreadsheet) || $tab==='') throw new RuntimeException('Invalid spreadsheet config');
    $now=time();
    $jwt=b64url(json_encode(['alg'=>'RS256','typ'=>'JWT'])).'.'.b64url(json_encode([
        'iss'=>$key['client_email'] ?? '', 'scope'=>'https://www.googleapis.com/auth/spreadsheets',
        'aud'=>'https://oauth2.googleapis.com/token','iat'=>$now,'exp'=>$now+3600]));
    if (!openssl_sign($jwt,$signature,(string)($key['private_key'] ?? ''),OPENSSL_ALGO_SHA256)) throw new RuntimeException('Signing failed');
    $token=postGoogle('https://oauth2.googleapis.com/token',http_build_query([
        'grant_type'=>'urn:ietf:params:oauth:grant-type:jwt-bearer','assertion'=>$jwt.'.'.b64url($signature)
    ]),['Content-Type: application/x-www-form-urlencoded']);
    if (!is_string($token['access_token'] ?? null)) throw new RuntimeException('No access token');
    $id=bin2hex(random_bytes(8));
    $date=(new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s');
    $range="'".str_replace("'","''",$tab)."'!A:H";
    $url='https://sheets.googleapis.com/v4/spreadsheets/'.rawurlencode($spreadsheet).'/values/'.rawurlencode($range).':append?valueInputOption=RAW&insertDataOption=INSERT_ROWS';
    $payload=json_encode(['majorDimension'=>'ROWS','values'=>[[$date,$id,$roleLabel,$org,$contact,$topic,$description,$schema['severity'][$si]]]],JSON_UNESCAPED_UNICODE|JSON_THROW_ON_ERROR);
    $result=postGoogle($url,$payload,['Content-Type: application/json','Authorization: Bearer '.$token['access_token']]);
    if ((int)($result['updates']['updatedRows'] ?? 0)!==1) throw new RuntimeException('Append not confirmed');
    reply(201,['ok'=>true,'id'=>$id]);
} catch (Throwable $e) {
    // Never log free text, credentials, request bodies or Google response bodies.
    error_log('Project feedback: write not confirmed');
    fail(503,'Сохранение не подтверждено. Если ошибка повторяется, обратитесь в Референс-центр.');
}
