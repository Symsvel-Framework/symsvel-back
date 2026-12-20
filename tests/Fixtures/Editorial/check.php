<?php

declare(strict_types=1);

use Doctrine\DBAL\DriverManager;
use SymSvel\Module\Auth\Token\DbalTokenStore;
use SymSvel\Module\Auth\Token\TokenFactory;
use SymSvel\Module\Auth\Token\TokenIssuer;
use SymSvel\Module\Auth\Token\TokenSubject;

$backend = realpath($argv[1] ?? '');
$variant = $argv[2] ?? '';
if ($backend === false || !is_file(dirname($backend).'/.editorial-fixture')
    || getenv('DATABASE_URL') !== 'sqlite:///'.$backend.'/var/qualification.sqlite'
    || !in_array($variant,['bo-only','all'],true)) {
    throw new RuntimeException('Isolated migrated editorial fixture required.');
}
require $backend.'/vendor/autoload.php';
$db = DriverManager::getConnection(['driver'=>'pdo_sqlite','path'=>$backend.'/var/qualification.sqlite']);
// Preserve the emitted URL and Host, connecting to the isolated static listener.
function qaStaticGet(string $url, ?string $expectedPath=null):void {
    $request=curl_init($url);
    curl_setopt_array($request,[
        CURLOPT_CONNECT_TO=>['127.0.0.1:18766:127.0.0.1:18767'],
        CURLOPT_PROXY=>'', CURLOPT_RETURNTRANSFER=>true, CURLOPT_TIMEOUT=>5,
    ]);
    $body=curl_exec($request);
    ensure(is_string($body),'Static HTTP transport failed.');
    ensure(curl_getinfo($request,CURLINFO_RESPONSE_CODE)===($expectedPath===null ? 404 : 200),'Unexpected static HTTP status.');
    if ($expectedPath!==null) {
        ensure(curl_getinfo($request,CURLINFO_CONTENT_TYPE)===getimagesize($expectedPath)['mime'],'Incorrect static image type.');
        ensure(hash('sha256',$body)===hash_file('sha256',$expectedPath),'Static bytes differ from projection.');
    }
}

function qaInterruptedMedia(array $urls,string $missing,string $storage,bool $complete=false):void
{
    ensure(count(array_unique($urls))===4 && count($urls)===4,'Incomplete withdrawal URL evidence.');
    $matched=false;
    foreach ($urls as $url) {
        ensure(preg_match('~\Ahttp://127\.0\.0\.1:18766/media/(image-projections/[a-f0-9]{32}\.[a-z]+)\z~D',$url,$parts)===1,'Invalid fixture projection URL.');
        $key=$parts[1];
        $matched=$matched || $key===$missing;
        qaStaticGet($url,($complete || $key===$missing) ? null : $storage.'/public/'.$key);
    }
    ensure($matched,'Missing projection was not in the published URL set.');
}

function ensure(bool $condition,string $message):void
{
    if (!$condition) throw new RuntimeException($message);
}
function http(string $path,int $status,string $method='GET',?array $payload=null,?string $token=null,?string $file=null,bool $binary=false,bool $statusOnly=false):array
{
    $origin = str_starts_with($path,'/apibo/') ? 'bo' : (str_contains($path,'/front/') ? 'front' : 'app');
    $headers = ['Accept: '.($binary?'application/octet-stream':'application/json'),'Origin: https://'.$origin.'.qualification.test'];
    if ($token !== null) $headers[]='Authorization: Bearer '.$token;
    if ($payload !== null) $headers[]='Content-Type: application/json';
    $received=[];
    $curl=curl_init('http://127.0.0.1:18766'.$path);
    curl_setopt_array($curl,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>getenv('SYMSVEL_QA_ENABLE_IMAGES')==='1'?90:15,
        CURLOPT_HEADERFUNCTION=>static function($curl,string $line)use(&$received):int{
            if (str_contains($line,':')) {[$key,$value]=explode(':',$line,2);$received[strtolower(trim($key))]=trim($value);}
            return strlen($line);
        }]);
    if ($payload!==null) curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($payload,JSON_THROW_ON_ERROR));
    if ($file!==null) curl_setopt($curl,CURLOPT_POSTFIELDS,['file'=>new CURLFile($file,str_ends_with($file,'.png')?'image/png':'text/plain',str_ends_with($file,'.png')?'source.png':'notice.txt')]);
    $body=curl_exec($curl);
    $actual=(int)curl_getinfo($curl,CURLINFO_RESPONSE_CODE);
    ensure(is_string($body),$path.' transport failed');
    ensure($actual===$status,$method.' '.$path.' status '.$actual.' expected '.$status);
    if ($statusOnly) return [];
    if ($binary) {
        ensure(str_contains($received['cache-control']??'','no-store'),'Binary cache policy missing.');
        ensure(str_starts_with($received['content-type']??'','application/octet-stream'),'Unsafe binary MIME.');
        ensure(str_contains($received['content-disposition']??'','attachment'),'Missing attachment disposition.');
        return ['bytes'=>$body];
    }
    return json_decode($body,true,32,JSON_THROW_ON_ERROR);
}

try {
    http('/api/health',200);
    $admin=(int)$db->fetchOne('SELECT id FROM symsvel_admins WHERE email = ?',['dev@qualification.test']);
    ensure($admin>0,'Missing native admin.');
    $issuer=new TokenIssuer(new DbalTokenStore($db),new TokenFactory());
    $now=new DateTimeImmutable('now',new DateTimeZone('UTC'));
    $bo=$issuer->issue(new TokenSubject('bo',$admin),$now)->access->raw;
    if (($argv[3]??null)==='recovery') {
        ensure($variant==='all' && getenv('SYMSVEL_QA_ENABLE_IMAGES')==='1','Active recovery fixture required.');
        $e=json_decode(file_get_contents(dirname($backend).'/.symsvel/qa-image-recovery.json'),true,32,JSON_THROW_ON_ERROR);
        $path='/apibo/contents/'.$e['content'];
        $storage=dirname($backend).'/storage';
        ensure($db->fetchOne('SELECT state FROM symsvel_content_public_projections WHERE id=?',[$e['id']])===false,'Explicit recovery did not acknowledge the interrupted intent.');
        ensure(count(glob($storage.'/public/image-projections/*')?:[])===3,'Recovery command unexpectedly removed other files.');
        qaInterruptedMedia($e['urls'],$e['key'],$storage);
        http('/apiopen/contents/front/fr/id/'.$e['content'],404);
        $current=http($path,200,token:$bo)['data']['exposure']['front'];
        ensure($current['visibility']==='hidden' && $current['generation']===2,'Committed visibility changed during maintenance.');
        http($path.'/exposure/front',409,'PUT',['generation'=>1,'visibility'=>'hidden'],$bo);
        ensure(count(glob($storage.'/public/image-projections/*')?:[])===3,'Stale CAS touched storage.');
        qaInterruptedMedia($e['urls'],$e['key'],$storage);
        http('/apiopen/contents/front/fr/id/'.$e['content'],404);
        http($path.'/exposure/front',200,'PUT',['generation'=>$current['generation'],'visibility'=>'hidden'],$bo);
        ensure((glob($storage.'/public/image-projections/*')?:[])===[],'Explicit fresh-CAS withdrawal left public bytes.');
        qaInterruptedMedia($e['urls'],$e['key'],$storage,true);
        http('/apiopen/contents/front/fr/id/'.$e['content'],404);
        ensure((int)$db->fetchOne('SELECT COUNT(*) FROM symsvel_content_public_projections')===0,'Withdrawal recovery left unresolved obligations.');
        ensure(hash_file('sha256',$storage.'/private/'.$e['original'])===$e['original_digest'],'Recovery modified original.');
        // Reuse the private source under a different role after recovery.
        $upload=$e['upload'];
        $prepared=http($path.'/fr/images/'.$upload.'/cover',200,'POST',token:$bo)['data'];
        ensure($prepared['document']['id']===$upload,'Cover preparation changed the source identity.');
        http($path.'/fr/publish-draft',200,'PUT',[
            'generation'=>2,'title'=>'Native cover','body'=>'<p>Test image</p>',
            'seo_title'=>'','seo_description'=>'','attachments'=>[],'cover_id'=>$upload,
        ],$bo);
        $coverUrl=null;
        foreach (['front','app'] as $scope) {
            $page='/apiopen/contents/'.$scope.'/fr/id/'.$e['content'];
            http($page,404);
            $exposure=http($path,200,token:$bo)['data']['exposure'][$scope];
            ensure($exposure['visibility']==='hidden','Publication changed hidden exposure.');
            http($path.'/exposure/'.$scope,200,'PUT',['generation'=>$exposure['generation'],'visibility'=>'public'],$bo);
            $published=http($page,200)['data'];
            ensure($published['attachments']===[] && $published['cover']['id']===$upload,'Cover leaked into the gallery or changed identity.');
            $slots=$published['cover']['variants'];
            ensure(array_keys($slots)===['cover'],'Unexpected cover slots.');
            $url=$slots['cover'];
            ensure(preg_match('~\Ahttp://127\.0\.0\.1:18766/media/(image-projections/[a-f0-9]{32}\.[a-z]+)\z~D',$url,$parts)===1,'Invalid cover URL.');
            $coverUrl??=$url;
            ensure($url===$coverUrl && !in_array($url,$e['urls'],true),'Cover sharing or URL rotation failed.');
            $coverPath=$storage.'/public/'.$parts[1];
            qaStaticGet($url,$coverPath);
        }
        qaInterruptedMedia($e['urls'],$e['key'],$storage,true);
        foreach (['front','app'] as $scope) {
            $exposure=http($path,200,token:$bo)['data']['exposure'][$scope];
            http($path.'/exposure/'.$scope,200,'PUT',['generation'=>$exposure['generation'],'visibility'=>'hidden'],$bo);
            http('/apiopen/contents/'.$scope.'/fr/id/'.$e['content'],404);
            qaStaticGet($coverUrl,$scope==='front' ? $coverPath : null);
        }
        ensure((glob($storage.'/public/image-projections/*')?:[])===[],'Cover withdrawal left public bytes.');
        ensure((int)$db->fetchOne('SELECT COUNT(*) FROM symsvel_content_public_projections')===0,'Cover withdrawal left journal entries.');
        ensure(hash_file('sha256',$storage.'/private/'.$e['original'])===$e['original_digest'],'Cover processing modified the private source.');
        echo "Real Tooling recovery followed by explicit current CAS completed all withdrawals.\n";
        return;
    }
    $app=null;
    if ($variant==='all') {
        $db->insert('symsvel_users',['id'=>7,'email'=>'user@qualification.test',
            'password_hash'=>password_hash('Qualification-Only-2026!',PASSWORD_ARGON2ID),'enabled'=>1,
            'created_at'=>'2026-12-01 00:00:00','email_verified_at'=>'2026-12-01 00:00:00']);
        $app=$issuer->issue(new TokenSubject('app',7),$now)->access->raw;
        http('/api/auth/me',200,token:$app);
        http('/apibo/contents',401,token:$app);
    } else {
        ensure(!$db->createSchemaManager()->tablesExist(['symsvel_users']),'BO-only installed Users.');
    }
    http('/apibo/auth/me',200,token:$bo);
    // The native Documents policy is module-managed, not a generic editable
    // setting. Access and CAS must work in the real Back kernel even while
    // the native image worker is deliberately unavailable.
    http('/apibo/documents/image-policy',401);
    if ($app !== null) http('/apibo/documents/image-policy',401,token:$app);
    $policy = http('/apibo/documents/image-policy',200,token:$bo)['data'];
    ensure(is_array($policy['policy'] ?? null) && preg_match('/\A[a-f0-9]{64}\z/D',$policy['revision'] ?? '')===1,'Image policy missing after native Setup.');
    ensure(!in_array('documents.image_policy',array_column(http('/apibo/settings',200,token:$bo)['data'],'key'),true),'Module-managed image policy leaked into generic settings.');
    http('/apibo/settings/documents.image_policy',404,'PUT',['value'=>'{}'],$bo);
    $changed = $policy['policy'];
    $changed['coverMaxWidth'] -= 1;
    $saved = http('/apibo/documents/image-policy',200,'PUT',['policy'=>$changed,'revision'=>$policy['revision']],$bo)['data'];
    ensure($saved['policy']===$changed && $saved['revision']!==$policy['revision'],'Native policy replacement mismatch.');
    http('/apibo/documents/image-policy',409,'PUT',['policy'=>$policy['policy'],'revision'=>$policy['revision']],$bo);
    $restored = http('/apibo/documents/image-policy',200,'PUT',['policy'=>$policy['policy'],'revision'=>$saved['revision']],$bo)['data'];
    ensure($restored['policy']===$policy['policy'],'Native policy restoration failed.');

    http('/apibo/contents',401);
    http('/apibo/menus/runtime/en/shell.sidebar',401);
    $navigation=http('/apibo/menus/native',200,token:$bo)['data'];
    ensure($navigation['multilingual']===false,'Fresh Setup must expose monolingual mode.');
    http('/apibo/settings/languages.multilingual',200,'PUT',['value'=>true],$bo);
    ensure(http('/apibo/menus/native',200,token:$bo)['data']['multilingual']===true,'Menus did not reflect the native language setting.');
    http('/apibo/settings/languages.multilingual',200,'PUT',['value'=>false],$bo);
    ensure(http('/apibo/menus/native',200,token:$bo)['data']['multilingual']===false,'Menus did not reflect disabled multilingual mode.');
    ensure(count($navigation['placements'])===($variant==='all'?6:1),'Unexpected native shell placements.');
    ensure(in_array('native.contents',$navigation['boReferences'],true) && in_array('native.menus',$navigation['boReferences'],true) && in_array('native.settings',$navigation['boReferences'],true),'Installed native BO references missing.');
    ensure(in_array('native.users',$navigation['boReferences'],true)===($variant==='all'),'Users navigation installation mismatch.');
    ensure(array_filter($navigation['routes'],static fn(array $route):bool=>$route['scope']==='bo')===[],'Central BO route catalogue remains.');
    ensure(http('/apibo/menus',200,token:$bo)['data']===[],'Native menu probe exposed generic inventory.');
    http('/apibo/menus',405,'POST',['scope'=>'bo','key'=>'arbitrary'],$bo,statusOnly:true);
    http('/apibo/menus/definitions',404,token:$bo,statusOnly:true);
    http('/apibo/menus/'.str_repeat('a',32).'/tree',404,'PUT',['generation'=>0,'items'=>[]],$bo,statusOnly:true);
    http('/apibo/menus/placements/bo/shell.sidebar',404,'PUT',['generation'=>0,'menu_id'=>null],$bo,statusOnly:true);
    http('/apibo/menus/native/bo/shell.topbar',404,token:$bo);
    if ($variant==='bo-only') {
        http('/apibo/menus/native/front/shell.footer',404,token:$bo);
        http('/apibo/menus/native/app/shell.main',404,token:$bo);
    }
    $context=http('/apibo/contents/context',200,token:$bo)['data'];
    ensure($context['multilingual']===false && $context['canEdit'] && $context['canPublish'],'Native editorial context mismatch.');
    ensure(array_column(array_values(array_filter($context['languages'],static fn(array $row):bool=>$row['primary'])),'iso_code')===['en'],'Editorial primary language mismatch.');
    $definitions=array_column(http('/apibo/contents/definitions',200,token:$bo)['data'],null,'key');
    ensure(array_key_exists('gdpr.privacy_policy',$definitions),'Actual GDPR provider missing from Contents catalogue.');
    ensure($definitions['gdpr.privacy_policy']['id']===null,'Implicit editorial creation.');
    $key='/apiopen/contents/front/en/key/gdpr.privacy_policy';
    http($key,404);
    $id=http('/apibo/contents/definitions/gdpr.privacy_policy/provision',200,'POST',token:$bo)['data']['id'];
    ensure(http('/apibo/contents/definitions/gdpr.privacy_policy/provision',200,'POST',token:$bo)['data']['id']===$id,'Provision not idempotent.');
    $base='/apibo/contents/'.$id;
    http($base.'/locales',201,'POST',['locale'=>'en','slug'=>'qualification-privacy'],$bo);
    // ADR 0004: retained legal history must be explicitly enabled before publishing.
    $revisionMode=http($base,200,token:$bo)['data'];
    ensure($revisionMode['revision']===false,'Unexpected default official versioning.');
    http($base.'/revision-mode',200,'PUT',['revision'=>true,'revision_generation'=>$revisionMode['revision_generation']],$bo);
    $file=$backend.'/var/qualification-attachment.txt';
    file_put_contents($file,'Editorial attachment fixture.');
    $upload=http($base.'/en/documents',201,'POST',token:$bo,file:$file)['data']['id'];
    $draft=['generation'=>0,'title'=>'Qualification policy','body'=>'<p>Published fixture</p>','seo_title'=>'','seo_description'=>'','attachments'=>[$upload]];
    http($base.'/en/draft',200,'PUT',$draft,$bo);
    http($base.'/exposure/front',200,'PUT',['generation'=>0,'visibility'=>'public'],$bo);
    http($key,404);
    $download='/apiopen/contents/front/en/id/'.$id.'/revisions/1/documents/'.$upload;
    http($download,404);
    http($base.'/en/publish',200,'POST',['generation'=>1,'draft_revision'=>1],$bo);
    $published=http($key,200)['data'];
    ensure($published['id']===$id && $published['revision']===1 && $published['title']==='Qualification policy','Public declaration mismatch.');
    ensure(http($download,200,binary:true)['bytes']==='Editorial attachment fixture.','Downloaded bytes mismatch.');
    http('/apiopen/contents/app/en/key/gdpr.privacy_policy',404);
    http('/apiopen/contents/front/fr/key/gdpr.privacy_policy',404);
    if ($variant==='all') {
        $page=['id'=>1,'parent'=>null,'position'=>0,'kind'=>'page','target'=>$id,'labels'=>[]];
        http('/apibo/menus/native/front/shell.footer',400,'PUT',['generation'=>0,'placementGeneration'=>0,'enabled'=>true,'items'=>[$page]],$bo);
        $membership='/apibo/menus/content/'.$id;
        http($membership,401);
        http($membership,401,token:$app);
        http('/apibo/menus/content/'.str_repeat('b',32),404,token:$bo);
        $choices=http($membership,200,token:$bo)['data'];
        ensure(count($choices)===5,'Editorial selector did not expose fixed destinations.');
        $selection=array_map(static fn(array $row):array=>[
            'scope'=>$row['scope'],'key'=>$row['key'],'generation'=>$row['generation'],
            'placementGeneration'=>$row['placementGeneration'],
            'selected'=>$row['scope']==='front' && $row['key']==='shell.footer',
        ],$choices);
        $saved=http($membership,200,'PUT',['selection'=>$selection],$bo)['data'];
        ensure(count(array_filter($saved,static fn(array $row):bool=>$row['selected']))===1,'Editorial membership save failed.');
        http($membership,409,'PUT',['selection'=>$selection],$bo);
        $footer=http('/apibo/menus/native/front/shell.footer',200,token:$bo)['data'];
        ensure($footer['items']===[$page],'Editorial link not appended.');
        http('/apibo/menus/native/front/shell.footer',400,'PUT',[
            'generation'=>$footer['generation'],'placementGeneration'=>$footer['placementGeneration'],'enabled'=>true,'items'=>[],
        ],$bo);
        $links=http('/apiopen/menus/front/en/shell.footer',200)['data'];
        ensure(count($links)===1 && $links[0]['href']==='/pages/en/qualification-privacy','Actual Contents-to-Menus service bridge missing.');
    } else {
        http('/apiopen/menus/front/en/shell.footer',404);
        ensure(http('/apibo/menus/content/'.$id,200,token:$bo)['data']===[],'BO-only editorial selector exposed absent destinations.');
    }
    // Real editorial hierarchy and membership bridge, not seeded tree rows.
    $section=http('/apibo/contents',201,'POST',['kind'=>'section'],$bo)['data']['id'];
    $article=http('/apibo/contents',201,'POST',['kind'=>'page'],$bo)['data']['id'];
    foreach ([$section=>'qualification-section',$article=>'qualification-article'] as $contentId=>$slug) {
        $path='/apibo/contents/'.$contentId;
        http($path.'/locales',201,'POST',['locale'=>'en','slug'=>$slug],$bo);
        http($path.'/en/draft',200,'PUT',['generation'=>0,'title'=>$slug,'body'=>'<p>Text</p>','seo_title'=>'','seo_description'=>''],$bo);
        http($path.'/en/publish',200,'POST',['generation'=>1,'draft_revision'=>1],$bo);
        http($path.'/exposure/front',200,'PUT',['generation'=>0,'visibility'=>'public'],$bo);
    }
    $articleMembership='/apibo/menus/content/'.$article;
    $selectionFor=static fn(array $rows,array $keys):array=>array_map(static fn(array $row):array=>[
        'scope'=>$row['scope'],'key'=>$row['key'],'generation'=>$row['generation'],
        'placementGeneration'=>$row['placementGeneration'],'selected'=>in_array($row['scope'].':'.$row['key'],$keys,true),
    ],$rows);
    if ($variant==='all') {
        $choices=http($articleMembership,200,token:$bo)['data'];
        $saved=http($articleMembership,200,'PUT',['selection'=>$selectionFor($choices,['front:shell.footer'])],$bo)['data'];
        ensure(count(array_filter($saved,static fn(array $row):bool=>$row['selected']))===1,'Solo article association failed.');
        $before=http('/apibo/menus/native/front/shell.footer',200,token:$bo)['data'];
    } else {
        ensure(http($articleMembership,200,token:$bo)['data']===[],'BO-only article has menu destinations.');
    }
    $articlePath='/apibo/contents/'.$article;
    $generation=http($articlePath,200,token:$bo)['data']['structure_generation'];
    $moved=http($articlePath.'/structure',200,'PUT',['generation'=>$generation,'parent_id'=>$section,'before'=>null],$bo)['data']['generation'];
    $child=http('/apiopen/contents/front/en/pages/qualification-article',200)['data'];
    ensure(($child['navigation']['parent']['id']??null)===$section,'Published parent link missing.');
    $parent=http('/apiopen/contents/front/en/pages/qualification-section',200)['data'];
    ensure(array_column($parent['navigation']['articles']['items'],'id')===[$article],'Published child collection mismatch.');
    ensure(array_column(http('/apiopen/contents/front/en/id/'.$section.'/children/page?offset=0',200)['data']['items'],'id')===[$article],'Public child endpoint mismatch.');
    if ($variant==='all') {
        $attached=http($articleMembership,200,token:$bo)['data'];
        ensure(count(array_filter($attached,static fn(array $row):bool=>$row['eligible']))===0,'Attached article still eligible for new links.');
        ensure(count(array_filter($attached,static fn(array $row):bool=>$row['selected']))===1,'Move removed an existing membership.');
        ensure(http('/apibo/menus/native/front/shell.footer',200,token:$bo)['data']===$before,'Move changed the menu tree or generations.');
        http($articleMembership,400,'PUT',['selection'=>$selectionFor($attached,['front:shell.footer','front:shell.main'])],$bo);
        ensure(http('/apibo/menus/native/front/shell.footer',200,token:$bo)['data']===$before,'Rejected selection changed the footer.');
        $links=http('/apiopen/menus/front/en/shell.footer',200)['data'];
        ensure(in_array('/pages/en/qualification-article',array_column($links,'href'),true),'Existing published article link disappeared.');
        http($articleMembership,200,'PUT',['selection'=>$selectionFor($attached,[])],$bo);
        ensure(!in_array('/pages/en/qualification-article',array_column(http('/apiopen/menus/front/en/shell.footer',200)['data'],'href'),true),'Explicit removal failed.');
    }
    http($articlePath.'/structure',200,'PUT',['generation'=>$moved,'parent_id'=>null,'before'=>null],$bo);
    ensure(http('/apiopen/contents/front/en/pages/qualification-article',200)['data']['navigation']['parent']===null,'Solo article still has a parent.');
    if ($variant==='all') {
        $choices=http($articleMembership,200,token:$bo)['data'];
        ensure(count(array_filter($choices,static fn(array $row):bool=>$row['eligible']))===5,'Standalone eligibility not restored.');
        $saved=http($articleMembership,200,'PUT',['selection'=>$selectionFor($choices,['front:shell.footer'])],$bo)['data'];
        http($articleMembership,200,'PUT',['selection'=>$selectionFor($saved,[])],$bo);
    }
    // Qualify deletion against actual installed modules and public HTTP routes.
    $sectionPath='/apibo/contents/'.$section;
    $sectionMembership='/apibo/menus/content/'.$section;
    if ($variant==='all') {
        $choices=http($sectionMembership,200,token:$bo)['data'];
        http($sectionMembership,200,'PUT',['selection'=>$selectionFor($choices,['front:shell.footer'])],$bo);
        ensure(in_array('/pages/en/qualification-section',array_column(http('/apiopen/menus/front/en/shell.footer',200)['data'],'href'),true),'Section link missing before deletion.');
    }
    $generation=http($articlePath,200,token:$bo)['data']['structure_generation'];
    http($articlePath.'/structure',200,'PUT',['generation'=>$generation,'parent_id'=>$section,'before'=>null],$bo);
    $plan=http($sectionPath.'/deletion',200,token:$bo)['data'];
    ensure($plan['sections']===0 && $plan['articles']===1,'Deletion descendant counts mismatch.');
    http($sectionPath,200,'DELETE',['strategy'=>'move','target'=>null,'generation'=>$plan['generation']],$bo);
    http('/apiopen/contents/front/en/pages/qualification-section',404);
    ensure(http('/apiopen/contents/front/en/pages/qualification-article',200)['data']['navigation']['parent']===null,'Relocated article publication was lost.');
    http($sectionPath,404,token:$bo);
    if ($variant==='all') {
        $trashed=http($sectionMembership,200,token:$bo)['data'];
        ensure(count(array_filter($trashed,static fn(array $row):bool=>$row['eligible']))===0,'Trashed section eligible for new links.');
        ensure(count(array_filter($trashed,static fn(array $row):bool=>$row['selected']))===1,'Trashed section membership was silently erased.');
        ensure(!in_array('/pages/en/qualification-section',array_column(http('/apiopen/menus/front/en/shell.footer',200)['data'],'href'),true),'Trashed section remained publicly linked.');
        http($sectionMembership,400,'PUT',['selection'=>$selectionFor($trashed,['front:shell.footer','front:shell.main'])],$bo);
        http($sectionMembership,200,'PUT',['selection'=>$selectionFor($trashed,[])],$bo);
    }
    $trash=http('/apibo/contents/trash',200,token:$bo)['data'];
    ensure(in_array($section,array_column($trash['items'],'id'),true),'Deleted section absent from trash.');
    http($sectionPath.'/restore-trash',200,'POST',['generation'=>$trash['generation']],$bo);
    http($sectionPath,200,token:$bo);
    http('/apiopen/contents/front/en/pages/qualification-section',404);
    $generation=http($articlePath,200,token:$bo)['data']['structure_generation'];
    http($articlePath.'/structure',200,'PUT',['generation'=>$generation,'parent_id'=>$section,'before'=>null],$bo);
    $plan=http($sectionPath.'/deletion',200,token:$bo)['data'];
    http($sectionPath,200,'DELETE',['strategy'=>'trash','target'=>null,'generation'=>$plan['generation']],$bo);
    http('/apiopen/contents/front/en/pages/qualification-article',404);
    $trash=http('/apibo/contents/trash',200,token:$bo)['data'];
    ensure(in_array($article,array_column($trash['items'],'id'),true),'Recursive deletion missed article.');
    http($sectionPath.'/restore-trash',200,'POST',['generation'=>$trash['generation']],$bo);
    ensure(http($articlePath,200,token:$bo)['data']['parent_id']===$section,'Restored batch lost child relationship.');
    http('/apiopen/contents/front/en/pages/qualification-article',404);
    $route=['id'=>1,'parent'=>null,'position'=>0,'kind'=>'route','target'=>'native.contents','labels'=>[]];
    $payload=['generation'=>0,'placementGeneration'=>0,'enabled'=>true,'items'=>[$route]];
    $invalidChild=['id'=>2,'parent'=>1,'position'=>0,'kind'=>'separator','target'=>null,'labels'=>[]];
    http('/apibo/menus/native/bo/shell.sidebar',400,'PUT',array_replace($payload,['items'=>[$route,$invalidChild]]),$bo);
    http('/apibo/menus/native/bo/shell.sidebar',200,'PUT',$payload,$bo);
    http('/apibo/menus/native/bo/shell.sidebar',409,'PUT',$payload,$bo);
    $runtime=http('/apibo/menus/runtime/en/shell.sidebar',200,token:$bo)['data'];
    ensure($runtime['configured']===true && array_column($runtime['items'],'nativeKey')===['native.contents'] && $runtime['items'][0]['href']===null,'Native Auth/ACL symbolic menu resolution failed.');
    if ($app!==null) {
        http('/apibo/menus/runtime/en/shell.sidebar',401,token:$app);
        http('/api/menus/runtime/en/shell.sidebar',401,token:$bo);
        $route['target']='native.dashboard';
        $payload=['generation'=>0,'placementGeneration'=>0,'enabled'=>true,'items'=>[$route]];
        http('/apibo/menus/native/app/shell.sidebar',200,'PUT',$payload,$bo);
        ensure(array_column(http('/api/menus/runtime/en/shell.sidebar',200,token:$app)['data']['items'],'href')===['/dashboard'],'App principal menu failed.');
        ensure(http('/apiopen/menus/app/en/shell.sidebar',200)['data']===[],'Authenticated route leaked to public menu.');
        $payload['generation']=$payload['placementGeneration']=1;
        $payload['enabled']=false;
        $disabled=http('/apibo/menus/native/app/shell.sidebar',200,'PUT',$payload,$bo)['data'];
        ensure($disabled['items']===[$route] && !$disabled['enabled'],'Disabled App tree was not retained.');
        ensure(http('/api/menus/runtime/en/shell.sidebar',200,token:$app)['data']===['configured'=>false,'items'=>[]],'Disabled App menu still rendered.');
        $payload['generation']=$payload['placementGeneration']=2;
        $payload['enabled']=true;
        http('/apibo/menus/native/app/shell.sidebar',200,'PUT',$payload,$bo);
        ensure(array_column(http('/api/menus/runtime/en/shell.sidebar',200,token:$app)['data']['items'],'href')===['/dashboard'],'App reactivation lost its tree.');
        http('/api/menus/runtime/en/shell.topbar',404,token:$app);
    }
    http($base.'/en/draft',200,'PUT',array_replace($draft,['generation'=>2,'attachments'=>[],'title'=>'Replacement']),$bo);
    ensure(http($key,200)['data']['revision']===1,'Draft leaked into publication.');
    http($base.'/en/publish',200,'POST',['generation'=>3,'draft_revision'=>3],$bo);
    http($download,404);
    ensure(count(http($base.'/en/revisions/1',200,token:$bo)['data']['attachments'])===1,'Historical official attachment lost.');
    $versions=http($base.'/en/official-versions',200,token:$bo)['data'];
    ensure(array_column($versions,'version_number')===[2,1] && array_column($versions,'revision')===[3,1],'Official numbers must not follow technical revision numbers.');
    $listed=array_column(http('/apibo/contents',200,token:$bo)['data'],null,'id');
    ensure(($listed[$id]['titles']['en']??null)==='Replacement','BO editorial title missing.');
    http($base.'/en/unpublish',200,'POST',['generation'=>4,'published_revision'=>3],$bo);
    http($key,404);
    if ($variant==='all') ensure(http('/apiopen/menus/front/en/shell.footer',200)['data']===[],'Withdrawn locale remains visible in menu.');
    http($base.'/en/publish',200,'POST',['generation'=>5,'draft_revision'=>3],$bo);
    ensure(http($key,200)['data']['revision']===3,'Re-publication failed.');
    http($base.'/exposure/front',200,'PUT',['generation'=>1,'visibility'=>'hidden'],$bo);
    http($key,404);
    if ($variant==='all') ensure(http('/apiopen/menus/front/en/shell.footer',200)['data']===[],'Hidden page remains visible in menu.');
    // Ordinary content retains the current draft and publication, not obsolete technical history.
    $ordinary='/apibo/contents/'.http('/apibo/contents',201,'POST',['kind'=>'page'],$bo)['data']['id'];
    http($ordinary.'/locales',201,'POST',['locale'=>'en','slug'=>'ordinary-retention'],$bo);
    $ordinaryDraft=['generation'=>0,'title'=>'Original','body'=>'<p>Text</p>','seo_title'=>'','seo_description'=>''];
    http($ordinary.'/en/draft',200,'PUT',$ordinaryDraft,$bo);
    http($ordinary.'/en/publish',200,'POST',['generation'=>1,'draft_revision'=>1],$bo);
    http($ordinary.'/en/draft',200,'PUT',array_replace($ordinaryDraft,['generation'=>2,'title'=>'Updated']),$bo);
    http($ordinary.'/en/revisions/1',200,token:$bo);
    http($ordinary.'/en/publish',200,'POST',['generation'=>3,'draft_revision'=>3],$bo);
    http($ordinary.'/en/revisions/1',404,token:$bo);
    http($ordinary.'/en/revisions/3',200,token:$bo);
    ensure(http($ordinary.'/en/official-versions',200,token:$bo)['data']===[],'Ordinary content created official history.');
    echo "Real editorial publication, private file download/revocation, GDPR declaration, official/ordinary retention and native menu authorization passed.\n";
    if (getenv('SYMSVEL_QA_ENABLE_IMAGES')==='1') {
        ensure($variant==='all' && $app!==null,'Complete active fixture required.');
        require __DIR__.'/check-images.php';
    }
} finally {
    $db->close();
}
