<?php

namespace Tests\Feature;

use Tests\TestCase;

class ExampleTest extends TestCase
{
    public function test_the_homepage_opens_the_existing_resolvehub_system(): void
    {
        $this->get('/')
            ->assertRedirect(config('resolvehub.system_url'));
    }
}
