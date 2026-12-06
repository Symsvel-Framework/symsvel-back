#!/usr/bin/env bash
# Real Symfony/Doctrine CLI against an isolated SQLite database. Only the
# optional package's installed.json record is synthetic; no production DB.
set -euo pipefail
root="$(cd "$(dirname "$0")/../../.." && pwd -P)"
tmp="$(mktemp -d)"
trap 'rm -rf -- "$tmp"' EXIT
mkdir "$tmp/backend"
rsync -a --exclude=.git --exclude=var --exclude=.symcore-ci --exclude=.env.local --exclude=.env.local.php "$root/" "$tmp/backend/"
cd "$tmp/backend"
mkdir -p ../.symsvel .symsvel var
printf '{"schema":1,"status":"completed"}\n' > ../.symsvel/setup.json
cat > .env.local <<'ENV'
APP_ENV=prod
APP_DEBUG=0
APP_SECRET=symsvel-fixture-only-secret-never-production
DATABASE_URL="sqlite:///%kernel.project_dir%/var/deployment.sqlite"
ENV
export APP_ENV=prod APP_DEBUG=0
# Baseline project schema contains an already-executed newer native version.
# The optional module is then delivered with an older pending version.
find migrations -maxdepth 1 -type f -name 'Version*.php' -delete
cat > migrations/Version20261201000002.php <<'PHP'
<?php
declare(strict_types=1);
namespace DoctrineMigrations;
use Doctrine\DBAL\Schema\Schema;
use Doctrine\Migrations\AbstractMigration;
final class Version20261201000002 extends AbstractMigration
{
    public function up(Schema $schema): void {
        $this->addSql('CREATE TABLE retained_data (value VARCHAR(32))');
        $this->addSql("INSERT INTO retained_data (value) VALUES ('keep')");
    }
    public function down(Schema $schema): void {$this->addSql('DROP TABLE retained_data');}
}
PHP
php bin/console doctrine:migrations:migrate --env=prod --no-interaction
php "$root/tests/Fixtures/Deployment/prepare-production-module.php" "$tmp/backend"
before="$(sha256sum migrations/Version20261201000001.php)"
if php bin/console symsvel:production:migrate --env=prod --no-interaction; then
    echo 'Maintenance confirmation bypassed' >&2
    exit 1
fi
test ! -f ../.symsvel/migrations.json
php bin/console symsvel:production:migrate --env=prod --no-interaction --maintenance-confirmed
test "$before" = "$(sha256sum migrations/Version20261201000001.php)"
php "$root/tests/Fixtures/Deployment/verify-production-module.php" "$tmp/backend"
php bin/console symsvel:production:migrate --env=prod --no-interaction --maintenance-confirmed
php "$root/tests/Fixtures/Deployment/verify-production-module.php" "$tmp/backend"
test ! -e ../.symsvel/production-migrations.json
echo 'Native Symfony production command: older pending Doctrine migration, backup, receipts, retained data and idempotent retry qualified.'
