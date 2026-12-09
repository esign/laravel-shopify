<?php

namespace Esign\LaravelShopify\Tests\Feature;

use Esign\LaravelShopify\ShopifyServiceProvider;
use Esign\LaravelShopify\Tests\TestCase;
use Illuminate\Support\ServiceProvider;
use Orchestra\Testbench\Attributes\DefineEnvironment;

class MigrationConfigurationTest extends TestCase
{
    protected function disableMigrations($app): void
    {
        $app['config']->set('shopify.run_migrations', false);
    }

    private function packageMigrationPath(): string
    {
        return realpath(__DIR__.'/../../database/migrations');
    }

    private function registeredMigrationPaths(): array
    {
        return array_map('realpath', $this->app['migrator']->paths());
    }

    public function test_loads_package_migrations_by_default(): void
    {
        $this->assertContains($this->packageMigrationPath(), $this->registeredMigrationPaths());
    }

    #[DefineEnvironment('disableMigrations')]
    public function test_package_migrations_can_be_disabled(): void
    {
        $this->assertNotContains($this->packageMigrationPath(), $this->registeredMigrationPaths());
    }

    #[DefineEnvironment('disableMigrations')]
    public function test_migrations_stay_publishable_when_disabled(): void
    {
        $published = ServiceProvider::pathsToPublish(
            ShopifyServiceProvider::class,
            'shopify-migrations'
        );

        $this->assertArrayHasKey(
            $this->packageMigrationPath().'/',
            array_combine(array_map(fn ($p) => realpath($p).'/', array_keys($published)), $published)
        );
    }
}
