<?php
declare(strict_types=1);
// Reuse existing server-only PDO configuration.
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
$publicGate=dirname(__DIR__).'/.private/project-feedback-public.enabled.php';
$publicEnabled=is_readable($publicGate) && (require $publicGate)===true;
if (($_SERVER['REQUEST_METHOD'] ?? '')==='GET') {
    reply(200,['ok'=>true,'public_enabled'=>$publicEnabled]);
}
if (($_SERVER['REQUEST_METHOD'] ?? '')!=='POST') {header('Allow: GET, POST');fail(405,'Используйте форму на сайте.');}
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
// Until explicit production activation, only authenticated operators may submit synthetic tests.
if (!$publicEnabled) {
    if (!session_start()) fail(503,'Форма временно недоступна.');
    $adminGate=dirname(__DIR__).'/.private/project-feedback-admin.enabled.php';
    if (empty($_SESSION['conference_dashboard_auth']) || !is_readable($adminGate) || (require $adminGate)!==true) {
        session_write_close();
        fail(403,'Приём обращений пока не открыт. Форма доступна для внутреннего тестирования.');
    }
} else {
    session_name('rclsmo_project_feedback');
    session_set_cookie_params(['lifetime'=>0,'path'=>'/api/project-feedback.php','secure'=>true,'httponly'=>true,'samesite'=>'Strict']);
    if (!session_start()) fail(503,'Форма временно недоступна.');
}
// Basic browser throttle; production hosting should additionally limit requests by IP.
if (time()-(int)($_SESSION['project_feedback_last_attempt'] ?? 0)<15) {session_write_close();fail(429,'Подождите немного перед повторной отправкой.');}
$_SESSION['project_feedback_last_attempt']=time();
session_write_close();
try {
    // Reuse the production connection used by conference-feedback.php.
    $pdo = require dirname(__DIR__) . '/.private/db.php';
    if (!$pdo instanceof PDO) throw new RuntimeException('DB unavailable');
    $pdo->setAttribute(PDO::ATTR_ERRMODE, PDO::ERRMODE_EXCEPTION);
    $lockHeld=false;
    $limited=false;
    try {
        if ($publicEnabled) {
            // Global cap without collecting IP addresses.
            $lockHeld=(int)$pdo->query("SELECT GET_LOCK('rclsmo_project_feedback_rate', 2)")->fetchColumn()===1;
            if (!$lockHeld) throw new RuntimeException('Rate limiter busy');
            $clock=new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow'));
            $rate=$pdo->prepare('SELECT COUNT(*) FROM project_feedback WHERE created_at >= ?');
            $rate->execute([$clock->modify('-1 minute')->format('Y-m-d H:i:s')]);
            $limited=(int)$rate->fetchColumn()>=60;
            $rate->execute([$clock->modify('-1 hour')->format('Y-m-d H:i:s')]);
            $limited=$limited||(int)$rate->fetchColumn()>=300;
            $rate->closeCursor();
        }
        if (!$limited) {
            $id=bin2hex(random_bytes(8));
            $date=(new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s');
            $stmt=$pdo->prepare('INSERT INTO project_feedback (reference_id, created_at, employee_category, organization, contact, topic, description, severity) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
            $stmt->execute([$id,$date,$roleLabel,$org!==''?$org:null,$contact!==''?$contact:null,$topic,$description,$schema['severity'][$si]]);
            if ($stmt->rowCount()!==1) throw new RuntimeException('Insert not confirmed');
        }
    } finally {
        if ($lockHeld) $pdo->query("SELECT RELEASE_LOCK('rclsmo_project_feedback_rate')");
    }
    if ($limited) {header('Retry-After: 60');fail(429,'Слишком много обращений. Повторите попытку позднее.');}
    reply(201,['ok'=>true,'id'=>$id]);
} catch (Throwable $e) {
    error_log('Project feedback: database write not confirmed');
    fail(503,'Сохранение не подтверждено. Если ошибка повторяется, обратитесь в Референс-центр.');
}
