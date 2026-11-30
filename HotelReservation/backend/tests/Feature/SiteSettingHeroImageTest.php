<?php

namespace Tests\Feature;

use App\Models\SiteSetting;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class SiteSettingHeroImageTest extends TestCase
{
    use RefreshDatabase;

    private const TINY_PNG_B64 = 'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII=';

    private function fakePng(string $name): UploadedFile
    {
        return UploadedFile::fake()->createWithContent(
            $name,
            base64_decode(self::TINY_PNG_B64, true) ?: ''
        );
    }

    private function createUserWithRole(string $role): User
    {
        return User::create([
            'name'     => ucfirst($role) . ' User',
            'email'    => $role . '-' . uniqid() . '@example.test',
            'password' => Hash::make('Password@123'),
            'role'     => $role,
            'status'   => 'active',
        ]);
    }

    public function test_public_can_fetch_default_hero_image_setting(): void
    {
        Storage::fake('public');

        $this->getJson('/api/settings/hero-image')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.image_url', null)
            ->assertJsonPath('data.is_custom', false);

        $this->get('/api/settings/hero-image/file')->assertStatus(404);
    }

    public function test_unauthenticated_and_non_admin_users_cannot_modify_hero_image(): void
    {
        Storage::fake('public');

        $this->postJson('/api/settings/hero-image', ['image' => $this->fakePng('hero.png')])->assertStatus(401);
        $this->deleteJson('/api/settings/hero-image')->assertStatus(401);

        foreach (['guest', 'receptionist', 'billing', 'housekeeping', 'service_staff'] as $role) {
            Sanctum::actingAs($this->createUserWithRole($role));

            $this->post('/api/settings/hero-image', [
                'image'    => $this->fakePng("hero-{$role}.png"),
                'alt_text' => 'Unauthorized',
            ], ['Accept' => 'application/json'])->assertStatus(403);

            $this->deleteJson('/api/settings/hero-image')->assertStatus(403);
        }
    }

    public function test_admin_can_upload_replace_serve_and_reset_hero_image(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->createUserWithRole('admin'));

        $uploadResponse = $this->post('/api/settings/hero-image', [
            'image'    => $this->fakePng('lobby.png'),
            'alt_text' => 'Sảnh chính khách sạn sau khi cập nhật',
        ], ['Accept' => 'application/json']);

        $uploadResponse->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.is_custom', true)
            ->assertJsonPath('data.alt_text', 'Sảnh chính khách sạn sau khi cập nhật');

        $imageUrl = $uploadResponse->json('data.image_url');
        $this->assertNotNull($imageUrl);
        $this->assertStringContainsString('/api/settings/hero-image/file', $imageUrl);

        $firstPath = SiteSetting::where('key', 'hero_image')->value('value');
        $this->assertNotNull($firstPath);
        Storage::disk('public')->assertExists($firstPath);

        $this->get('/api/settings/hero-image/file')->assertOk();

        // Replace with a second image and ensure the old file is cleaned up
        $this->post('/api/settings/hero-image', [
            'image'    => $this->fakePng('suite.png'),
            'alt_text' => 'Ảnh phòng hạng sang mới',
        ], ['Accept' => 'application/json'])->assertOk();

        $secondPath = SiteSetting::where('key', 'hero_image')->value('value');
        $this->assertNotSame($firstPath, $secondPath);
        Storage::disk('public')->assertMissing($firstPath);
        Storage::disk('public')->assertExists($secondPath);

        // Public guest endpoint reflects the updated hero image
        $this->getJson('/api/settings/hero-image')
            ->assertOk()
            ->assertJsonPath('data.is_custom', true)
            ->assertJsonPath('data.alt_text', 'Ảnh phòng hạng sang mới');

        // Admin resets back to default
        $this->deleteJson('/api/settings/hero-image')
            ->assertOk()
            ->assertJsonPath('data.is_custom', false)
            ->assertJsonPath('data.image_url', null);

        Storage::disk('public')->assertMissing($secondPath);
        $this->get('/api/settings/hero-image/file')->assertStatus(404);
    }
}
