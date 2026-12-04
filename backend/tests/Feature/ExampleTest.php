<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    /**
     * O backend do S.A.E não serve página em `/` (somente API).
     * O health check nativo do Laravel fica em `/up` (bootstrap/app.php).
     */
    public function test_health_check_responds_successfully(): void
    {
        $this->get('/up')->assertOk();
    }

    public function test_removed_diagnostic_route_is_not_exposed(): void
    {
        $this->get('/cript')->assertNotFound();
    }
}
