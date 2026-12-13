@setup
    $host = $host ?? (getenv('DEPLOY_HOST') ?: '');
    $user = $user ?? (getenv('DEPLOY_USER') ?: '');
    $port = (string) ($port ?? (getenv('DEPLOY_PORT') ?: '22'));
    $repo = $repo ?? (getenv('DEPLOY_REPO') ?: '');
    $branch = $branch ?? (getenv('DEPLOY_BRANCH') ?: 'production');
    $baseDir = rtrim($baseDir ?? (getenv('DEPLOY_BASE_DIR') ?: '/var/www/marketing-app'), '/');
    $keepReleases = (int) ($keepReleases ?? (getenv('KEEP_RELEASES') ?: 5));
    $phpVersionFile = $phpVersionFile ?? (getenv('DEPLOY_PHP_VERSION_FILE') ?: '/etc/marketing-php-version');
    $horizonService = $horizonService ?? (getenv('DEPLOY_HORIZON_SERVICE') ?: 'marketing-horizon');
    $reverbService = $reverbService ?? (getenv('DEPLOY_REVERB_SERVICE') ?: 'marketing-reverb');

    if (! empty($__task)) {
        if ($host === '' || $user === '') {
            throw new RuntimeException('DEPLOY_HOST and DEPLOY_USER (or --host and --user) are required.');
        }

        if (in_array($__task, ['deploy', 'clone-release'], true) && $repo === '') {
            throw new RuntimeException('DEPLOY_REPO (or --repo) is required for deployment.');
        }
    }

    $sshTarget = ($user !== '' && $host !== '')
        ? ($port !== '' && $port !== '22'
            ? sprintf('-p %s %s@%s', $port, $user, $host)
            : sprintf('%s@%s', $user, $host))
        : 'localhost';

    $releasesDir = $baseDir.'/releases';
    $sharedDir = $baseDir.'/'.($sharedName ?? (getenv('DEPLOY_SHARED_DIR') ?: 'shared-live'));
    $release = date('YmdHis');
    $releaseDir = $releasesDir.'/'.$release;
@endsetup

@servers(['vps' => [$sshTarget]])

@story('deploy')
    backup-database
    clone-release
    install-dependencies
    prepare-release
    activate-release
    reload-services
    cleanup-releases
@endstory

@task('backup-database', ['on' => 'vps'])
    set -euo pipefail
    mkdir -p ~/backups
    DB_NAME="$(grep '^DB_DATABASE=' "{{ $sharedDir }}/.env" | cut -d= -f2 | tr -d '"')"
    echo "==> Backing up database ${DB_NAME}"
    sudo mysqldump --single-transaction --quick "${DB_NAME}" | gzip > ~/backups/predeploy-{{ $release }}.sql.gz
    ls -1t ~/backups/predeploy-*.sql.gz | tail -n +11 | xargs -r rm -f
@endtask

@task('clone-release', ['on' => 'vps'])
    set -euo pipefail
    mkdir -p ~/.ssh && chmod 700 ~/.ssh
    ssh-keygen -F github.com >/dev/null 2>&1 || ssh-keyscan -H github.com >> ~/.ssh/known_hosts
    echo "==> Cloning {{ $branch }} into {{ $releaseDir }}"
    git clone --depth 1 --branch "{{ $branch }}" "{{ $repo }}" "{{ $releaseDir }}"
@endtask

@task('install-dependencies', ['on' => 'vps'])
    set -euo pipefail
    cd "{{ $releaseDir }}"
    echo "==> Linking shared .env and storage"
    ln -sfn "{{ $sharedDir }}/.env" .env
    rm -rf storage
    ln -sfn "{{ $sharedDir }}/storage" storage

    echo "==> Installing Composer dependencies"
    composer install --no-dev --no-interaction --prefer-dist --optimize-autoloader --ignore-platform-req=php

    echo "==> Building frontend assets"
    npm ci --no-audit --no-fund
    npm run build
    rm -rf node_modules
@endtask

@task('prepare-release', ['on' => 'vps'])
    set -euo pipefail
    cd "{{ $releaseDir }}"
    mkdir -p bootstrap/cache
    chmod -R ug+rwx bootstrap/cache

    echo "==> Running Laravel storage:link, migrations, and caches"
    php artisan storage:link --force
    php artisan migrate --force
    php artisan optimize
    php artisan view:cache
    php artisan event:cache
    php artisan module:cache || true
@endtask

@task('activate-release', ['on' => 'vps'])
    set -euo pipefail
    echo "==> Switching current symlink atomically to {{ $release }}"
    ln -sfn "{{ $releaseDir }}" "{{ $baseDir }}/current_tmp"
    mv -Tf "{{ $baseDir }}/current_tmp" "{{ $baseDir }}/current"
@endtask

@task('reload-services', ['on' => 'vps'])
    set -euo pipefail
    PHP_VER="$(cat "{{ $phpVersionFile }}")"
    echo "==> Reloading PHP ${PHP_VER}-FPM, {{ $horizonService }}, and {{ $reverbService }}"
    sudo systemctl reload "php${PHP_VER}-fpm"
    php "{{ $baseDir }}/current/artisan" horizon:terminate || true
    sudo supervisorctl start "{{ $horizonService }}" || true
    sudo supervisorctl restart "{{ $reverbService }}" || sudo supervisorctl start "{{ $reverbService }}"
@endtask

@task('cleanup-releases', ['on' => 'vps'])
    set -euo pipefail
    cd "{{ $releasesDir }}"
    ls -1dt */ | grep -v '^bootstrap/$' | tail -n +{{ $keepReleases + 1 }} | xargs -r rm -rf
    echo "==> Deploy {{ $release }} complete!"
@endtask

@task('rollback', ['on' => 'vps'])
    set -euo pipefail
    CURRENT="$(basename "$(readlink -f "{{ $baseDir }}/current")")"
    PREVIOUS="$(ls -1t "{{ $releasesDir }}" | grep -v "^${CURRENT}$" | grep -v "^bootstrap$" | head -n 1)"
    if [ -z "$PREVIOUS" ]; then
        echo "No previous release available to roll back to."
        exit 1
    fi
    echo "==> Rolling back from $CURRENT to $PREVIOUS"
    ln -sfn "{{ $releasesDir }}/$PREVIOUS" "{{ $baseDir }}/current_tmp"
    mv -Tf "{{ $baseDir }}/current_tmp" "{{ $baseDir }}/current"
    PHP_VER="$(cat "{{ $phpVersionFile }}")"
    sudo systemctl reload "php${PHP_VER}-fpm"
    php "{{ $baseDir }}/current/artisan" horizon:terminate || true
    sudo supervisorctl start "{{ $horizonService }}" || true
    sudo supervisorctl restart "{{ $reverbService }}" || true
    echo "==> Rolled back to $PREVIOUS"
@endtask

@task('restart-workers', ['on' => 'vps'])
    set -euo pipefail
    php "{{ $baseDir }}/current/artisan" horizon:terminate || true
    sudo supervisorctl start "{{ $horizonService }}" || true
    sudo supervisorctl restart "{{ $reverbService }}" || true
    sudo supervisorctl status
@endtask

@task('status', ['on' => 'vps'])
    set -euo pipefail
    echo "Current release: $(readlink -f "{{ $baseDir }}/current")"
    sudo supervisorctl status
    free -h
    df -h /
@endtask
