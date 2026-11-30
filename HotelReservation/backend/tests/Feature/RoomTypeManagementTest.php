<?php

namespace Tests\Feature;

use App\Models\Room;
use App\Models\RoomType;
use App\Models\RoomTypeImage;
use App\Models\User;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Hash;
use Illuminate\Support\Facades\Storage;
use Laravel\Sanctum\Sanctum;
use Tests\TestCase;

class RoomTypeManagementTest extends TestCase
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

    public function test_public_can_list_and_show_room_types_with_images(): void
    {
        $type = RoomType::create([
            'name'        => 'Deluxe Garden',
            'base_price'  => 900000,
            'max_guests'  => 2,
            'bed_count'   => 1,
            'bed_type'    => 'Queen',
            'area_sqm'    => 32,
            'amenities'   => ['wifi', 'ac'],
            'description' => 'Phòng hướng vườn yên tĩnh.',
        ]);

        Room::create([
            'room_number'     => '205',
            'room_type_id'    => $type->id,
            'room_type'       => $type->name,
            'price_per_night' => 900000,
            'floor'           => 2,
            'status'          => 'available',
        ]);

        $this->getJson('/api/room-types')
            ->assertOk()
            ->assertJsonPath('status', 'success')
            ->assertJsonPath('data.0.name', 'Deluxe Garden')
            ->assertJsonPath('data.0.rooms_count', 1);

        $this->getJson("/api/room-types/{$type->id}")
            ->assertOk()
            ->assertJsonPath('data.description', 'Phòng hướng vườn yên tĩnh.')
            ->assertJsonPath('data.images', []);
    }

    public function test_non_admin_cannot_create_update_or_manage_room_type_images(): void
    {
        Storage::fake('public');
        $type = RoomType::create([
            'name'       => 'Standard',
            'base_price' => 500000,
            'max_guests' => 2,
        ]);

        $this->postJson('/api/room-types', [
            'name'       => 'VIP',
            'base_price' => 2000000,
            'max_guests' => 4,
        ])->assertStatus(401);

        foreach (['guest', 'receptionist', 'billing', 'housekeeping', 'service_staff'] as $role) {
            Sanctum::actingAs($this->createUserWithRole($role));

            $this->postJson('/api/room-types', [
                'name'       => 'VIP-' . $role,
                'base_price' => 2000000,
                'max_guests' => 4,
            ])->assertStatus(403);

            $this->patchJson("/api/room-types/{$type->id}", [
                'base_price' => 600000,
            ])->assertStatus(403);

            $this->post("/api/room-types/{$type->id}/images", [
                'images' => [$this->fakePng('room.png')],
            ], ['Accept' => 'application/json'])->assertStatus(403);
        }
    }

    public function test_admin_can_create_update_room_type_and_manage_up_to_five_images(): void
    {
        Storage::fake('public');
        Sanctum::actingAs($this->createUserWithRole('admin'));

        $createRes = $this->postJson('/api/room-types', [
            'name'        => 'Executive Suite',
            'base_price'  => 1400000,
            'max_guests'  => 3,
            'bed_count'   => 2,
            'bed_type'    => 'King + Sofa',
            'area_sqm'    => 48,
            'amenities'   => ['wifi', 'ac', 'bathtub', 'wifi'],
            'description' => 'Phòng Executive rộng rãi.',
        ]);

        $createRes->assertStatus(201)
            ->assertJsonPath('data.name', 'Executive Suite')
            ->assertJsonPath('data.amenities', ['wifi', 'ac', 'bathtub']);

        $typeId = (int) $createRes->json('data.id');
        $room = Room::create([
            'room_number'     => '501',
            'room_type_id'    => $typeId,
            'room_type'       => 'Executive Suite',
            'price_per_night' => 1400000,
            'floor'           => 5,
            'status'          => 'available',
        ]);

        // Update name & price, verify linked room.room_type stays in sync
        $this->patchJson("/api/room-types/{$typeId}", [
            'name'        => 'Executive Panorama',
            'base_price'  => 1600000,
            'description' => 'Phòng Executive view toàn cảnh.',
        ])->assertOk()
          ->assertJsonPath('data.name', 'Executive Panorama');

        $this->assertDatabaseHas('rooms', [
            'id'        => $room->id,
            'room_type' => 'Executive Panorama',
        ]);

        // Upload 3 images first, then 2 more (total 5)
        $upload1 = $this->post("/api/room-types/{$typeId}/images", [
            'images' => [
                $this->fakePng('p1.png'),
                $this->fakePng('p2.png'),
                $this->fakePng('p3.png'),
            ],
            'alt_text' => 'Ảnh Executive',
        ], ['Accept' => 'application/json']);

        $upload1->assertStatus(201);
        $this->assertCount(3, $upload1->json('data.images'));
        $this->assertTrue($upload1->json('data.images.0.is_primary'));
        $this->assertFalse($upload1->json('data.images.1.is_primary'));

        $upload2 = $this->post("/api/room-types/{$typeId}/images", [
            'images' => [
                $this->fakePng('p4.png'),
                $this->fakePng('p5.png'),
            ],
        ], ['Accept' => 'application/json']);

        $upload2->assertStatus(201);
        $this->assertCount(5, $upload2->json('data.images'));

        // 6th image must fail with 422
        $this->post("/api/room-types/{$typeId}/images", [
            'images' => [$this->fakePng('p6.png')],
        ], ['Accept' => 'application/json'])->assertStatus(422);

        $images = $upload2->json('data.images');
        $firstImgId = $images[0]['id'];
        $secondImgId = $images[1]['id'];

        // Public file endpoint works and rooms endpoint includes images
        $this->get("/api/room-types/{$typeId}/images/{$firstImgId}/file")->assertOk();
        $this->getJson("/api/rooms/{$room->id}")
            ->assertOk()
            ->assertJsonCount(5, 'data.room_type_detail.images');

        // Set second image as primary
        $this->patchJson("/api/room-types/{$typeId}/images/{$secondImgId}/primary")
            ->assertOk()
            ->assertJsonPath('data.images.0.id', $secondImgId)
            ->assertJsonPath('data.images.0.is_primary', true);

        // Delete current primary (secondImgId) -> another image becomes primary and file is removed
        $deletedPath = RoomTypeImage::findOrFail($secondImgId)->path;
        Storage::disk('public')->assertExists($deletedPath);

        $delRes = $this->deleteJson("/api/room-types/{$typeId}/images/{$secondImgId}");
        $delRes->assertOk();
        $this->assertCount(4, $delRes->json('data.images'));
        $this->assertTrue($delRes->json('data.images.0.is_primary'));
        Storage::disk('public')->assertMissing($deletedPath);

        // Single-file upload via 'image' field must persist both DB record and file
        $singleRes = $this->post("/api/room-types/{$typeId}/images", [
            'image'    => $this->fakePng('single.png'),
            'alt_text' => 'Ảnh đơn',
        ], ['Accept' => 'application/json']);

        $singleRes->assertStatus(201);
        $this->assertCount(5, $singleRes->json('data.images'));
        $lastImg = collect($singleRes->json('data.images'))->last();
        $storedSinglePath = RoomTypeImage::findOrFail($lastImg['id'])->path;
        Storage::disk('public')->assertExists($storedSinglePath);
    }
}
