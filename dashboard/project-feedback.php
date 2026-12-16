<?php
declare(strict_types=1);
session_start();
header('Cache-Control: private, no-store, max-age=0');
header('X-Robots-Tag: noindex, nofollow, noarchive');
header('Referrer-Policy: no-referrer');
header('X-Content-Type-Options: nosniff');
header("Content-Security-Policy: default-src 'self'; style-src 'self' 'unsafe-inline'; frame-ancestors 'none'; base-uri 'self'; form-action 'self'");
if (empty($_SESSION['conference_dashboard_auth'])) { header('Location: /dashboard/'); exit; }
// Explicit operator-controlled access gate. Never enable until existing dashboard users are authorized.
$gate=dirname(__DIR__).'/.private/project-feedback-admin.enabled.php';
if (!is_readable($gate) || (require $gate)!==true) { http_response_code(403); exit('Доступ к проектной обратной связи пока не открыт.'); }
if (empty($_SESSION['project_feedback_csrf'])) $_SESSION['project_feedback_csrf']=bin2hex(random_bytes(32));
$csrf=(string)$_SESSION['project_feedback_csrf'];
session_write_close();
function ph($v): string {return htmlspecialchars((string)$v, ENT_QUOTES|ENT_SUBSTITUTE,'UTF-8');}
function pfInput($v,int $max): string {
    if (!is_string($v) || !preg_match('//u',$v) || mb_strlen($v,'UTF-8')>$max) throw new InvalidArgumentException('Проверьте длину полей.');
    return trim($v);
}
function pfCsv($v): string {
    $s=(string)$v;
    // Prevent formula execution when opening the export in spreadsheet applications.
    return preg_match('/^[\x00-\x20\p{Z}]*[=+@\-]/u',$s) || preg_match('/^[\t\r\n]/',$s) ? "'".$s : $s;
}
$statuses=['new'=>'Новое','in_progress'=>'В работе','resolved'=>'Отработано'];
$severity=['Блокирует работу (остановился процесс)','Создает неудобства, но работа идет','Предложение по улучшению'];
$status=is_string($_GET['status']??null)&&isset($statuses[$_GET['status']])?$_GET['status']:'';
$level=is_string($_GET['severity']??null)&&in_array($_GET['severity'],$severity,true)?$_GET['severity']:'';
$q=is_string($_GET['q']??null)?mb_substr(trim($_GET['q']),0,200,'UTF-8'):'';
$filters=['status'=>$status,'severity'=>$level,'q'=>$q];
function pfLink(array $filter,array $extra=[]):string {return '/dashboard/project-feedback.php?'.http_build_query(array_merge($filter,$extra));}
$where=[];$params=[];
if($status!==''){$where[]='status = ?';$params[]=$status;}
if($level!==''){$where[]='severity = ?';$params[]=$level;}
if($q!==''){$where[]='(INSTR(organization, ?) > 0 OR INSTR(topic, ?) > 0 OR INSTR(employee_category, ?) > 0 OR reference_id = ?)';array_push($params,$q,$q,$q,$q);}
$condition=$where?' WHERE '.implode(' AND ',$where):'';
$error='';$rows=[];$total=0;$pages=1;$page=max(1,(int)($_GET['page']??1));$stats=[];
try {
    $pdo=require dirname(__DIR__).'/.private/db.php';
    if(!$pdo instanceof PDO)throw new RuntimeException('DB unavailable');
    $pdo->setAttribute(PDO::ATTR_ERRMODE,PDO::ERRMODE_EXCEPTION);
    if(($_SERVER['REQUEST_METHOD']??'')==='POST'){
        $provided=$_POST['csrf']??null;
        if(!is_string($provided)||!hash_equals($csrf,$provided)){http_response_code(403);exit('Некорректный запрос.');}
        $id=filter_var($_POST['id']??null,FILTER_VALIDATE_INT,['options'=>['min_range'=>1]]);
        $new=$_POST['status']??null;
        if(!$id||!is_string($new)||!isset($statuses[$new]))throw new InvalidArgumentException('Некорректный статус.');
        $assigned=pfInput($_POST['assigned_to']??'',255);$comment=pfInput($_POST['internal_comment']??'',4000);
        $now=(new DateTimeImmutable('now',new DateTimeZone('Europe/Moscow')))->format('Y-m-d H:i:s');
        $stmt=$pdo->prepare("UPDATE project_feedback SET resolved_at=CASE WHEN ?='resolved' THEN COALESCE(resolved_at,?) ELSE NULL END,status=?,assigned_to=?,internal_comment=? WHERE id=?");
        $stmt->execute([$new,$now,$new,$assigned!==''?$assigned:null,$comment!==''?$comment:null,$id]);
        header('Location: '.pfLink($filters,['saved'=>1,'page'=>$page]),true,303);exit;
    }
    if(($_SERVER['REQUEST_METHOD']??'')!=='GET'){http_response_code(405);exit;}
    $columns='id,reference_id,created_at,employee_category,organization,contact,topic,description,severity,status,assigned_to,internal_comment,resolved_at';
    if(($_GET['export']??'')==='csv'){
        $stmt=$pdo->prepare('SELECT '.$columns.' FROM project_feedback'.$condition.' ORDER BY created_at DESC,id DESC');
        $stmt->execute($params);
        header('Content-Type: text/csv; charset=utf-8');
        header('Content-Disposition: attachment; filename="project-feedback.csv"');
        $out=fopen('php://output','wb');fwrite($out,"\xEF\xBB\xBF");
        fputcsv($out,['ID','Номер обращения','Дата МСК','Категория','МО','Контакт организации','Тема','Описание','Критичность','Статус','Ответственный','Внутренний комментарий','Дата закрытия МСК'],';','"','');
        while($row=$stmt->fetch(PDO::FETCH_ASSOC)){
            $row['status']=$statuses[$row['status']]??$row['status'];
            fputcsv($out,array_map('pfCsv',array_values($row)),';','"','');
        }
        fclose($out);exit;
    }
    $stats=$pdo->query("SELECT COUNT(*) AS all_count, COALESCE(SUM(status='new'),0) AS new_count, COALESCE(SUM(status='in_progress'),0) AS work_count, COALESCE(SUM(status='resolved'),0) AS resolved_count, COALESCE(SUM(status<>'resolved' AND severity='Блокирует работу (остановился процесс)'),0) AS critical_count FROM project_feedback")->fetch(PDO::FETCH_ASSOC);
    $stmt=$pdo->prepare('SELECT COUNT(*) FROM project_feedback'.$condition);$stmt->execute($params);$total=(int)$stmt->fetchColumn();
    $pages=max(1,(int)ceil($total/25));$page=min($page,$pages);$offset=($page-1)*25;
    $stmt=$pdo->prepare('SELECT '.$columns.' FROM project_feedback'.$condition.' ORDER BY created_at DESC,id DESC LIMIT 25 OFFSET '.$offset);$stmt->execute($params);$rows=$stmt->fetchAll(PDO::FETCH_ASSOC);
}catch(InvalidArgumentException $e){http_response_code(422);$error=$e->getMessage();}
catch(Throwable $e){http_response_code(503);$error='Операция не выполнена. Проверьте подключение и структуру таблицы.';}
?>
<!doctype html><html lang="ru"><head><meta charset="utf-8"><meta name="viewport" content="width=device-width,initial-scale=1"><meta name="robots" content="noindex,nofollow"><title>Проектная обратная связь · РЦЛСМО</title>
<style>
*{box-sizing:border-box}body{margin:0;background:#f4f7f5;color:#183126;font:15px Arial,sans-serif}main{max-width:1220px;margin:auto;padding:28px 20px}header,.row,.filters,.nav{display:flex;align-items:center;gap:12px;flex-wrap:wrap;justify-content:space-between}h1{font-size:30px;margin:6px 0}h2{font-size:19px;margin:8px 0}.muted{color:#64766c;font-size:13px}.btn,button{padding:10px 14px;background:#fff;border:1px solid #cddbd3;border-radius:10px;color:#214f3b;text-decoration:none;font:inherit;cursor:pointer}.primary{background:#214f3b;color:white}.stats{display:grid;grid-template-columns:repeat(5,1fr);gap:12px;margin:24px 0}.card,article{background:#fff;border:1px solid #dce7e1;border-radius:16px;padding:18px}.card strong{display:block;font-size:30px;margin-bottom:6px}.critical{color:#a82d35}.filters{justify-content:flex-start;margin:20px 0}input,select,textarea{font:inherit;border:1px solid #cddbd3;border-radius:9px;padding:10px;background:#fff;max-width:100%}article{margin:14px 0}.description{white-space:pre-wrap;overflow-wrap:anywhere;line-height:1.55}.tags{display:flex;gap:8px;flex-wrap:wrap;margin:10px 0}.tag{padding:5px 9px;border-radius:6px;background:#edf4ef;font-size:13px}.tag-critical{background:#fce8e7;color:#9c2531}details{border-top:1px solid #dce7e1;padding-top:12px;margin-top:16px}summary{cursor:pointer;font-weight:700}form.edit{display:grid;grid-template-columns:1fr 1fr;gap:12px;margin-top:14px}.edit label{display:grid;gap:6px}.wide{grid-column:1/-1}.edit button{justify-self:start}.notice{padding:14px;background:#e6f6ec;border-radius:10px}.error{background:#fff0ef;color:#8d302b;padding:15px;border-radius:10px}.nav{justify-content:center;margin:24px 0}@media(max-width:760px){.stats{grid-template-columns:repeat(2,1fr)}.edit{grid-template-columns:1fr!important}h1{font-size:25px}main{padding:18px 12px}.filters input,.filters select{width:100%}}
</style></head><body><main>
<header><div><div class="muted">Референс-центр лабораторной службы Московской области</div><h1>Обратная связь по централизации</h1><p class="muted">Закрытый реестр обращений · время МСК</p></div><div class="row"><a class="btn" href="/dashboard/">← Дашборд</a><a class="btn primary" href="<?=ph(pfLink($filters,['export'=>'csv']))?>">Выгрузить CSV для Excel</a></div></header>
<?php if($error!==''):?><p class="error"><?=ph($error)?></p><?php else:?>
<?php if(($_GET['saved']??'')==='1'):?><p class="notice">Изменения сохранены.</p><?php endif;?>
<section class="stats"><?php foreach(['all_count'=>'Всего','new_count'=>'Новые','work_count'=>'В работе','resolved_count'=>'Отработано','critical_count'=>'Критические открытые'] as $k=>$label):?><div class="card"><strong class="<?=$k==='critical_count'?'critical':''?>"><?=(int)($stats[$k]??0)?></strong><span class="muted"><?=ph($label)?></span></div><?php endforeach;?></section>
<form class="filters" method="get"><input name="q" value="<?=ph($q)?>" placeholder="МО, тема, категория, номер" aria-label="Поиск"><select name="status" aria-label="Статус"><option value="">Все статусы</option><?php foreach($statuses as $k=>$v):?><option value="<?=ph($k)?>" <?=$status===$k?'selected':''?>><?=ph($v)?></option><?php endforeach;?></select><select name="severity" aria-label="Критичность"><option value="">Любая критичность</option><?php foreach($severity as $v):?><option <?=$level===$v?'selected':''?> value="<?=ph($v)?>"><?=ph($v)?></option><?php endforeach;?></select><button>Показать</button><a class="btn" href="/dashboard/project-feedback.php">Сбросить</a></form>
<p class="muted">Найдено: <?=$total?> · сводка выше по всем обращениям</p>
<?php if(!$rows):?><div class="card">Обращений пока нет или они не соответствуют фильтрам.</div><?php endif;?>
<?php foreach($rows as $r):?><article><div class="row"><span class="muted">№ <?=ph($r['reference_id'])?> · <?=ph($r['created_at'])?></span><span class="tag"><?=ph($statuses[$r['status']]??$r['status'])?></span></div><h2><?=ph($r['topic'])?></h2><div class="tags"><span class="tag"><?=ph($r['employee_category'])?></span><span class="tag <?=$r['severity']===$severity[0]?'tag-critical':''?>"><?=ph($r['severity'])?></span></div><p><strong>МО:</strong> <?=ph($r['organization']?:'Не указана')?> · <strong>Контакт:</strong> <?=ph($r['contact']?:'Не указан')?></p><p class="description"><?=ph($r['description'])?></p><p class="muted">Ответственный: <?=ph($r['assigned_to']?:'Не назначен')?><?php if($r['resolved_at']):?> · Закрыто <?=ph($r['resolved_at'])?><?php endif;?></p><details><summary>Отработка обращения</summary><form method="post" class="edit" action="<?=ph(pfLink($filters,['page'=>$page]))?>"><input type="hidden" name="csrf" value="<?=ph($csrf)?>"><input type="hidden" name="id" value="<?=(int)$r['id']?>"><label>Статус<select name="status"><?php foreach($statuses as $k=>$v):?><option value="<?=ph($k)?>" <?=$r['status']===$k?'selected':''?>><?=ph($v)?></option><?php endforeach;?></select></label><label>Ответственный<input name="assigned_to" maxlength="255" value="<?=ph($r['assigned_to'])?>"></label><label class="wide">Внутренний комментарий<textarea name="internal_comment" maxlength="4000" rows="3"><?=ph($r['internal_comment'])?></textarea></label><button class="primary" type="submit">Сохранить</button></form></details></article><?php endforeach;?>
<nav class="nav"><?php if($page>1):?><a class="btn" href="<?=ph(pfLink($filters,['page'=>$page-1]))?>">← Назад</a><?php endif;?><span><?=$page?> / <?=$pages?></span><?php if($page<$pages):?><a class="btn" href="<?=ph(pfLink($filters,['page'=>$page+1]))?>">Далее →</a><?php endif;?></nav>
<?php endif;?></main></body></html>
