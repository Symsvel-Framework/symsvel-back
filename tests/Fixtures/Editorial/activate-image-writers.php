<?php

declare(strict_types=1);

// Test-only activation of the exact native DI bindings; do not alter a
// module checkout outside the marked private editorial fixture.
$backend=realpath($argv[1]??'');
$module=realpath($argv[2]??'');
if ($backend===false || $module!==dirname($backend).'/candidate-sources/module-contents'
    || !is_file(dirname($backend).'/.editorial-fixture')
    || realpath($backend.'/vendor/symsvel-framework/module-contents')!==$module) {
    throw new RuntimeException('Isolated candidate copy required.');
}
$path=$module.'/back/src/ContentsBundle.php';
$source=file_get_contents($path);
if (!is_string($source)) throw new RuntimeException('Candidate bundle unavailable.');
$changes=[
    "->setArgument('\$publication',null)->addTag('controller.service_arguments');" =>
        "->setArgument('\$publication',new Reference(EditorialImagePublication::class))->addTag('controller.service_arguments');",
    "->setArgument('\$publication',new ServiceClosureArgument(new Reference(EditorialImagePublication::class)));" =>
        "->setArgument('\$publication',new ServiceClosureArgument(new Reference(EditorialImagePublication::class)))\n            ->addTag('symsvel.languages.write_participant');",
    "->setArgument('\$settings',new ServiceClosureArgument(new Reference(SettingManager::class)));" =>
        "->setArgument('\$settings',new ServiceClosureArgument(new Reference(SettingManager::class)))\n            ->addTag('symsvel.settings.write_participant');",
];
foreach ($changes as $from=>$to) {
    if (substr_count($source,$from)!==1) throw new RuntimeException('Candidate writer declaration drift.');
    $source=str_replace($from,$to,$source);
}
if (file_put_contents($path,$source)===false) throw new RuntimeException('Cannot stage isolated writer bindings.');
