<?php

use App\Models\Database;
use App\Models\Deployment;
use App\Models\RedisUser;
use App\Models\Setting;
use App\Models\Site;
use App\Scripts\Script;
use App\Sites\SiteScripts;

/**
 * Run the site variables (and the owner check in them) against a temporary home folder,
 * then $after, and return the exit code and output.
 *
 * @return array{0: int, 1: string}
 */
function runSiteVars(Site $site, string $home, string $after = 'echo carried-on'): array
{
    $vars = Script::render('scripts.sites.partials.vars', SiteScripts::base($site))->contents;
    $vars = str_replace('SITE_HOME=/home/$SITE_USER', 'SITE_HOME='.escapeshellarg($home), $vars);

    $path = tempnam(sys_get_temp_dir(), 'vars');
    file_put_contents($path, "set -euo pipefail\n".$vars."\n".$after."\n");
    exec('bash '.escapeshellarg($path).' 2>&1', $output, $code);
    unlink($path);

    return [$code, implode("\n", $output)];
}

beforeEach(function () {
    $this->home = sys_get_temp_dir().'/panel-owner-'.bin2hex(random_bytes(4));
    $this->site = Site::factory()->create(['domain' => 'shop.test', 'system_user' => 'shop']);
    mkdir($this->home.'/shop.test', 0777, true);
});

afterEach(function () {
    exec('rm -rf '.escapeshellarg($this->home));
});

it('keeps one id per panel', function () {
    expect(Setting::panelId())->toMatch('/^[a-z0-9]{16}$/')
        ->and(Setting::panelId())->toBe(Setting::panelId());
});

it('claims a folder nobody owns yet', function () {
    [$code, $output] = runSiteVars($this->site, $this->home, 'claim_site; echo carried-on');

    expect($code)->toBe(0, $output)
        ->and(file_get_contents($this->home.'/shop.test/.panel-site'))
        ->toStartWith(Setting::panelId().' site-'.$this->site->id.' ');
});

it('carries on for its own site, even when the panel address changed', function () {
    file_put_contents($this->home.'/shop.test/.panel-site', Setting::panelId().' site-'.$this->site->id." https://old.example.com\n");

    [$code, $output] = runSiteVars($this->site, $this->home);

    expect($code)->toBe(0, $output)->and($output)->toContain('carried-on');
});

it('stops before touching a site another panel set up', function () {
    file_put_contents($this->home.'/shop.test/.panel-site', "abcdefabcdef1234 site-7 https://cloud.example.com\n");

    [$code, $output] = runSiteVars($this->site, $this->home);

    expect($code)->toBe(1)
        ->and($output)->toContain('belongs to another site, set up by https://cloud.example.com')
        ->and($output)->not->toContain('carried-on');
});

it('stops for an older site of this panel in the same folder', function () {
    file_put_contents($this->home.'/shop.test/.panel-site', Setting::panelId()." site-999 https://panel.test\n");

    [$code] = runSiteVars($this->site, $this->home);

    expect($code)->toBe(1);
});

it('writes the database settings into an existing .env on the first deploy only', function () {
    $database = Database::factory()->create(['server_id' => $this->site->server_id, 'site_id' => $this->site->id, 'name' => 'shop']);
    $deployment = Deployment::factory()->create(['site_id' => $this->site->id]);

    $setup = SiteScripts::create($this->site, $deployment, $database, null, false)->contents;
    $deploy = SiteScripts::deploy($this->site, $deployment, null)->contents;

    $resync = "The database and Redis settings in .env match the site's own.";
    expect($setup)->toContain($resync)
        ->and(substr($setup, strpos($setup, 'a .env left from an earlier')))->toContain("set_env \"\$SITE_ROOT/shared/.env\" DB_PASSWORD '{$database->password}'")
        ->and($setup)->toContain('claim_site')
        ->and($deploy)->not->toContain($resync)
        ->and($deploy)->toContain('[ -f "$SITE_MARKER" ] || claim_site');
});

it('writes the Redis settings into an existing .env on the first deploy', function () {
    $redis = RedisUser::factory()->create(['server_id' => $this->site->server_id, 'site_id' => $this->site->id, 'status' => RedisUser::STATUS_ACTIVE]);
    $deployment = Deployment::factory()->create(['site_id' => $this->site->id]);

    $setup = SiteScripts::create($this->site->fresh(), $deployment, null, null, false)->contents;
    $resync = substr($setup, strpos($setup, 'already there (an earlier attempt'));

    expect($resync)
        ->toContain("set_env \"\$SITE_ROOT/shared/.env\" REDIS_USERNAME '{$redis->username}'")
        ->toContain("set_env \"\$SITE_ROOT/shared/.env\" REDIS_PASSWORD '{$redis->password}'")
        ->toContain("set_env \"\$SITE_ROOT/shared/.env\" CACHE_STORE 'redis'")
        ->toContain('CACHE_DRIVER redis')
        // Without a database of its own, a Laravel site keeps whatever database settings it has.
        ->not->toContain('DB_PASSWORD');
});
