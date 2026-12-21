<?php

declare(strict_types=1);

// Included only by the isolated all-active HTTP fixture after its ordinary
// editorial regression checks; no module data is seeded for image operations.
ensure(function_exists('imagepng') && function_exists('posix_setrlimit') && function_exists('pcntl_alarm'),'Native image worker prerequisites missing.');
$imageContext=http('/apibo/contents/context',200,token:$bo)['data'];
ensure($imageContext['canEdit']===true && $imageContext['managedImages']===true,'Active editor did not advertise managed images.');
$storage=dirname($backend).'/storage';
$file=$backend.'/var/native-editorial-source.png';
$raster=imagecreatetruecolor(3840,960);
ensure(imagepng($raster,$file),'Synthetic fixture image unavailable.');
unset($raster);
$originalDigest=hash_file('sha256',$file);
http('/apibo/languages/fr',200,'PATCH',['active'=>false,'pre_open'=>true],$bo);
$imageId=http('/apibo/contents',201,'POST',['kind'=>'page'],$bo)['data']['id'];
$imageBase='/apibo/contents/'.$imageId;
foreach (['en','fr'] as $locale) {
    http($imageBase.'/locales',201,'POST',['locale'=>$locale,'slug'=>'native-image-'.$locale],$bo);
}
$beforeGeneric=(int)$db->fetchOne('SELECT COUNT(*) FROM symsvel_content_uploads WHERE content_id=?',[$imageId]);
http($imageBase.'/fr/documents',400,'POST',token:$bo,file:$file);
ensure((int)$db->fetchOne('SELECT COUNT(*) FROM symsvel_content_uploads WHERE content_id=?',[$imageId])===$beforeGeneric,'Generic image rejection left a reservation.');
$uploadRoute=$imageBase.'/fr/images/gallery';
http($uploadRoute,401,'POST',file:$file);
http($uploadRoute,401,'POST',token:$app,file:$file);
// Cancel a separate pending import before using the same source again.
$pending=http($uploadRoute,202,'POST',token:$bo,file:$file)['data'];
$pendingId=$pending['uploadId'];
$cancel=$imageBase.'/fr/images/'.$pendingId.'/gallery/'.$pending['confirmationId'];
$sourceQuery='SELECT d.storage_key FROM symsvel_content_uploads u JOIN symsvel_documents d ON d.id=u.document_id WHERE u.id=?';
$pendingKey=$db->fetchOne($sourceQuery,[$pendingId]);
ensure(is_string($pendingKey) && hash_file('sha256',$storage.'/private/'.$pendingKey)===$originalDigest,'Missing staged private source.');
http($cancel,401,'DELETE',token:$app);
http($cancel,400,'DELETE',['confirmed'=>true],$bo);
http(str_replace('/fr/images/','/en/images/',$cancel).'/confirm',409,'POST',['confirmed'=>true],$bo);
http(str_replace('/gallery/','/cover/',$cancel).'/confirm',409,'POST',['confirmed'=>true],$bo);
ensure(is_file($storage.'/private/'.$pendingKey),'Rejected request consumed the private source.');
$cancelled=http($cancel,200,'DELETE',token:$bo)['data'];
ensure($cancelled===['status'=>'cancelled'],'Unexpected cancellation response.');
clearstatcache(true,$storage.'/private/'.$pendingKey);
ensure(!file_exists($storage.'/private/'.$pendingKey) && $db->fetchOne($sourceQuery,[$pendingId])===false,'Cancelled import retained private source or binding.');
http($cancel.'/confirm',409,'POST',['confirmed'=>true],$bo);
ensure((glob($storage.'/public/image-projections/*')?:[])===[],'Cancelled import exposed public bytes.');

$warning=http($uploadRoute,202,'POST',token:$bo,file:$file)['data'];
ensure($warning['status']==='confirmation_required' && $warning['insufficient']===['modal'],'Small modal confirmation contract mismatch.');
$upload=$warning['uploadId'];
ensure($upload!==$pendingId && $warning['confirmationId']!==$pending['confirmationId'],'Reimport reused a cancelled identity.');
$confirm=$imageBase.'/fr/images/'.$upload.'/gallery/'.$warning['confirmationId'].'/confirm';
ensure(!in_array($upload,array_column(http($imageBase.'/fr/documents',200,token:$bo)['data'],'id'),true),'Pending image visible before confirmation.');
http($confirm,400,'POST',['confirmed'=>'true'],$bo);
$ready=http($confirm,200,'POST',['confirmed'=>true],$bo)['data'];
ensure($ready['document']['id']===$upload,'Confirmed upload identity changed.');
http($confirm,409,'POST',['confirmed'=>true],$bo);
$original=$db->fetchOne($sourceQuery,[$upload]);
ensure(is_string($original) && hash_file('sha256',$storage.'/private/'.$original)===$originalDigest,'Private source mutated.');
$draft=['generation'=>0,'title'=>'Native gallery','body'=>'<p>Test image</p>','seo_title'=>'','seo_description'=>'','attachments'=>[$upload],'cover_id'=>null];
http($imageBase.'/exposure/front',200,'PUT',['generation'=>0,'visibility'=>'public'],$bo);
http($imageBase.'/exposure/app',200,'PUT',['generation'=>0,'visibility'=>'public'],$bo);
http($imageBase.'/fr/publish-draft',200,'PUT',$draft,$bo);
$pageFor=static fn(string $scope,string $locale):string=>'/apiopen/contents/'.$scope.'/'.$locale.'/id/'.$imageId;
http($pageFor('front','fr'),404);
ensure((glob($storage.'/public/image-projections/*')?:[])===[],'Unexposed language created public files.');
http($imageBase.'/en/publish-draft',200,'PUT',$draft,$bo);
$variantsFor=static fn(string $scope,string $locale):array=>http($pageFor($scope,$locale),200)['data']['attachments'][0]['variants'];
$variants=$variantsFor('front','en');
qaStaticGet('http://127.0.0.1:18766/media/'.$original);
qaStaticGet('http://127.0.0.1:18766/private/'.$original);
$filesFor=static function(array $variants)use($storage):array {
    ensure(count($variants)===4 && array_diff(['thumbnail','list','cover','modal'],array_keys($variants))===[],'Managed image variants incomplete.');
    $paths=[];
    foreach ($variants as $url) {
        ensure(is_string($url) && preg_match('~\Ahttp://127\.0\.0\.1:18766/media/(image-projections/[a-f0-9]{32}\.[a-z]+)\z~D',$url,$m)===1,'Public image URL not a native projection.');
        $path=$storage.'/public/'.$m[1];
        ensure(is_file($path) && getimagesize($path)!==false,'Missing or invalid projected raster.');
        qaStaticGet($url,$path);
        $paths[]=$path;
    }
    ensure(count(array_unique($paths))===4,'Projection IDs unexpectedly reused between slots.');
    return $paths;
};
$paths=$filesFor($variants);
ensure($variantsFor('app','en')===$variants,'App and Front did not share projections.');
http($pageFor('front','en').'/revisions/1/documents/'.$upload,404);
http('/apibo/languages/fr',200,'PATCH',['active'=>true,'pre_open'=>false],$bo);
http('/apibo/settings/languages.multilingual',200,'PUT',['value'=>true],$bo);
ensure($variantsFor('front','fr')===$variants && $variantsFor('app','fr')===$variants,'Native language writers failed shared projection reconciliation.');
ensure((int)$db->fetchOne('SELECT COUNT(*) FROM symsvel_content_public_destinations')===16,'Unexpected shared destination count.');
http($imageBase.'/en/unpublish',200,'POST',['generation'=>2,'published_revision'=>1],$bo);
ensure($variantsFor('front','fr')===$variants,'Withdrawal disrupted the remaining locale.');
$filesFor($variants);
http('/apibo/settings/languages.multilingual',200,'PUT',['value'=>false],$bo);
http($pageFor('front','fr'),404);
ensure((glob($storage.'/public/image-projections/*')?:[])===[],'Last destination removal left public bytes.');
foreach ($paths as $path) ensure(!file_exists($path),'Old public URL retained bytes.');
http('/apibo/settings/languages.multilingual',200,'PUT',['value'=>true],$bo);
foreach ($variants as $url) qaStaticGet($url);
$new=$variantsFor('front','fr');
$filesFor($new);
foreach ($variants as $url) qaStaticGet($url);
ensure(array_intersect($variants,$new)===[],'Withdrawn immutable URL was reused.');
http('/apibo/languages/fr',200,'PATCH',['active'=>false,'pre_open'=>true],$bo);
http($pageFor('front','fr'),404);
ensure((glob($storage.'/public/image-projections/*')?:[])===[],'Language deactivation did not withdraw last public files.');
foreach ($new as $url) qaStaticGet($url);
ensure((int)$db->fetchOne('SELECT COUNT(*) FROM symsvel_content_public_projections')===0,'Projection ledger has unfinished or retained attempts.');
ensure(hash_file('sha256',$storage.'/private/'.$original)===$originalDigest,'Last withdrawal modified original bytes.');
echo "Real native HTTP image import, confirmation, publication, shared scopes/locales and withdrawal passed.\n";

// Simulate interruption after the visibility SQL commit: independent removal
// of the first exact public file is detected by the normal withdrawal owner.
http('/apibo/languages/fr',200,'PATCH',['active'=>true,'pre_open'=>false],$bo);
$interrupted=$variantsFor('front','fr');
$filesFor($interrupted);
http($imageBase.'/exposure/app',200,'PUT',['generation'=>1,'visibility'=>'hidden'],$bo);
$first=$db->fetchAssociative('SELECT p.id,d.storage_key FROM symsvel_content_public_projections p JOIN symsvel_documents d ON d.id=p.ready_id ORDER BY p.id LIMIT 1');
ensure(is_array($first) && is_file($storage.'/public/'.$first['storage_key']),'No exact projected file for interrupted withdrawal.');
ensure(unlink($storage.'/public/'.$first['storage_key']),'Unable to simulate independent removal.');
$result=http($imageBase.'/exposure/front',503,'PUT',['generation'=>1,'visibility'=>'hidden'],$bo);
// The real Core response subscriber prepends the functional maintenance snapshot.
ensure($result===['maintenance'=>false,'error'=>['code'=>'committed_write_incomplete']],'Postcommit failure did not retain its distinct HTTP contract.');
$exposure=http($imageBase,200,token:$bo)['data']['exposure']['front'];
ensure($exposure['visibility']==='hidden' && $exposure['generation']===2,'Committed visibility was incorrectly rolled back.');
http($pageFor('front','fr'),404);
ensure($db->fetchOne('SELECT state FROM symsvel_content_public_projections WHERE id=?',[$first['id']])==='withdrawing','Interrupted withdrawal intent not retained.');
ensure(count(glob($storage.'/public/image-projections/*')?:[])===3,'Remaining withdrawals lost their physical evidence.');
qaInterruptedMedia($interrupted,$first['storage_key'],$storage);
file_put_contents(dirname($backend).'/.symsvel/qa-image-recovery.json',json_encode([
    'id'=>$first['id'],'key'=>$first['storage_key'],'content'=>$imageId,
    'urls'=>$interrupted,'upload'=>$upload,'original'=>$original,'original_digest'=>$originalDigest,
],JSON_THROW_ON_ERROR));
echo "Real HTTP interruption leaves committed metadata and explicit recovery evidence.\n";
