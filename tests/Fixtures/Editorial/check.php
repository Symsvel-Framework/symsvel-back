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
    curl_setopt_array($curl,[CURLOPT_CUSTOMREQUEST=>$method,CURLOPT_HTTPHEADER=>$headers,CURLOPT_RETURNTRANSFER=>true,CURLOPT_TIMEOUT=>15,
        CURLOPT_HEADERFUNCTION=>static function($curl,string $line)use(&$received):int{
            if (str_contains($line,':')) {[$key,$value]=explode(':',$line,2);$received[strtolower(trim($key))]=trim($value);}
            return strlen($line);
        }]);
    if ($payload!==null) curl_setopt($curl,CURLOPT_POSTFIELDS,json_encode($payload,JSON_THROW_ON_ERROR));
    if ($file!==null) curl_setopt($curl,CURLOPT_POSTFIELDS,['file'=>new CURLFile($file,'text/plain','notice.txt')]);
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
    $definitions=array_column(http('/apibo/contents/definitions',200,token:$bo)['data'],null,'key');
    ensure(array_key_exists('gdpr.privacy_policy',$definitions),'Actual GDPR provider missing from Contents catalogue.');
    ensure($definitions['gdpr.privacy_policy']['id']===null,'Implicit editorial creation.');
    $key='/apiopen/contents/front/en/key/gdpr.privacy_policy';
    http($key,404);
    $id=http('/apibo/contents/definitions/gdpr.privacy_policy/provision',200,'POST',token:$bo)['data']['id'];
    ensure(http('/apibo/contents/definitions/gdpr.privacy_policy/provision',200,'POST',token:$bo)['data']['id']===$id,'Provision not idempotent.');
    $base='/apibo/contents/'.$id;
    http($base.'/locales',201,'POST',['locale'=>'en','slug'=>'qualification-privacy'],$bo);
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
    ensure(count(http($base.'/en/revisions/1',200,token:$bo)['data']['attachments'])===1,'Historical attachment lost.');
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
    echo "Real editorial publication, private file download/revocation, GDPR declaration and native menu authorization passed.\n";
} finally {
    $db->close();
}
