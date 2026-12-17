<?php

declare(strict_types=1);

namespace Tests\Feature;

use Tests\TestCase;

class AppBootTest extends TestCase
{
    public function test_application_boots_in_testing_environment(): void
    {
        $this->assertSame('testing', config('app.env'));
        $this->assertSame('mariadb', config('database.default'));
        $this->assertSame('laverkhata_test', config('database.connections.mariadb.database'));
    }
}
