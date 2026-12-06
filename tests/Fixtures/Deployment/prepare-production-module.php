<?php
declare(strict_types=1);

$backend = realpath($argv[1] ?? '') ?: throw new RuntimeException('Fixture backend required.');
require $backend.'/vendor/autoload.php';

$package = $backend.'/vendor/symsvel-framework/module-production-fixture';
mkdir($package.'/back', 0775, true);
mkdir($package.'/docs/dev', 0775, true);
mkdir($package.'/Migration', 0775, true);
file_put_contents($package.'/module.json', json_encode([
    'schema'=>1, 'name'=>'ProductionFixture', 'components'=>['back'=>'back'],
    'documentation'=>['dev'=>'docs/dev'], 'dependencies'=>[], 'extensions'=>[],
    'tables'=>['delivered_module'],
], JSON_THROW_ON_ERROR));
$source = $package.'/Migration/Version20261201000001.php';
file_put_contents($source, <<<'PHP_SOURCE'
<?php
declare(strict_types=1);
use Doctrine\DBAL\Schema\Schema;
final class FixtureMigration {
    public function up(Schema $schema): void {
        $table = $schema->createTable('delivered_module');
        $table->addColumn('id', 'integer');
        $table->setPrimaryKey(['id']);
    }
    public function down(Schema $schema): void {
        $schema->dropTable('delivered_module');
    }
}
PHP_SOURCE);
// Simulate the output of the *local* compiler before production delivery.
(new \SymSvel\Tooling\Module\ModuleMigrationCompiler())->compile($backend, [[
    'module'=>'production-fixture','name'=>basename($source),'path'=>$source,
    'sha256'=>hash_file('sha256',$source),
]]);
$installedPath = $backend.'/vendor/composer/installed.json';
$installed = json_decode((string) file_get_contents($installedPath), true, 512, JSON_THROW_ON_ERROR);
$installed['packages'][] = [
    'name'=>'symsvel-framework/module-production-fixture',
    'version'=>'dev-dev','install-path'=>'../symsvel-framework/module-production-fixture',
];
file_put_contents($installedPath, json_encode($installed, JSON_THROW_ON_ERROR));
