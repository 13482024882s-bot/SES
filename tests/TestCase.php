<?php

namespace Tests;

use Illuminate\Foundation\Application;
use Illuminate\Foundation\Testing\TestCase as BaseTestCase;
use Laravel\Fortify\Features;
use RuntimeException;

abstract class TestCase extends BaseTestCase
{
    private const TEST_DATABASE = 'student_enrollment_system_testing';

    /**
     * RefreshDatabase drops every table, so refuse to run against any other database
     * (for example when a cached configuration overrides phpunit.xml).
     */
    public function createApplication(): Application
    {
        $app = parent::createApplication();
        $database = $app['config']->get('database.connections.'.$app['config']->get('database.default').'.database');

        if ($database !== self::TEST_DATABASE) {
            throw new RuntimeException('Tests must use the ['.self::TEST_DATABASE."] database, not [{$database}]. Run php artisan config:clear.");
        }

        return $app;
    }

    protected function skipUnlessFortifyHas(string $feature, ?string $message = null): void
    {
        if (! Features::enabled($feature)) {
            $this->markTestSkipped($message ?? "Fortify feature [{$feature}] is not enabled.");
        }
    }
}
