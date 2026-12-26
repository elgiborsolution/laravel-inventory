<?php

use Illuminate\Support\Facades\File;

beforeEach(fn() => File::delete(config_path('inventory.php')));
afterEach(fn() => File::delete(config_path('inventory.php')));

it('publishes the config, keeps an edited file on rerun and overwrites it with --force', function (): void {
    $published = config_path('inventory.php');

    $this->artisan('inventory:install')->expectsOutputToContain('Next steps:')->assertSuccessful();
    expect(File::exists($published))->toBeTrue();

    File::put($published, "<?php return ['edited' => true];\n");
    $this->artisan('inventory:install')->assertSuccessful();
    expect(File::get($published))->toContain("'edited' => true");

    $this->artisan('inventory:install', ['--force' => true])->assertSuccessful();
    expect(File::get($published))->toBe(File::get(dirname(__DIR__, 2) . '/config/inventory.php'));
});

it('publishes no migrations', function (): void {
    $before = File::glob(database_path('migrations/*'));

    $this->artisan('inventory:install')->assertSuccessful();

    expect(File::glob(database_path('migrations/*')))->toBe($before);
});
