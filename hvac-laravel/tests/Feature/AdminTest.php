<?php

namespace Tests\Feature;

use App\Models\Callback;
use Tests\TestCase;

class AdminTest extends TestCase
{
    public function test_admin_is_hidden_without_a_password(): void
    {
        config(['assistant.admin_password' => null]);
        $this->get('/admin')->assertNotFound();
    }

    public function test_admin_requires_basic_auth_and_lists_callbacks(): void
    {
        config(['assistant.admin_user' => 'owner', 'assistant.admin_password' => 'secret']);
        Callback::create(['name' => 'Bilal', 'phone' => '03217654321', 'message' => 'Gas refill price']);

        $this->get('/admin')->assertUnauthorized();
        $this->withBasicAuth('owner', 'wrong')->get('/admin')->assertUnauthorized();

        $this->withBasicAuth('owner', 'secret')->get('/admin')
            ->assertOk()->assertSee('Gas refill price');

        $cb = Callback::first();
        $this->withBasicAuth('owner', 'secret')->post("/admin/callbacks/{$cb->id}/done")->assertRedirect();
        $this->assertSame('done', $cb->fresh()->status);
    }
}
