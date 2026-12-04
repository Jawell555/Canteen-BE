<?php

namespace Tests\Feature;

use App\Exceptions\CloudinaryException;
use App\Models\User;
use App\Services\CloudinaryService;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Schema;
use Laravel\Sanctum\Sanctum;
use Mockery;
use Tests\TestCase;

class ProfilePhotoTest extends TestCase
{
    use RefreshDatabase;

    private function createUser(string $role = 'customer', array $overrides = []): User
    {
        return User::create(array_merge([
            'name' => ucfirst($role).' User',
            'email' => $role.'_'.uniqid().'@example.com',
            'password' => 'secret123',
            'role' => $role,
            'is_active' => true,
        ], $overrides));
    }

    /**
     * Minimal valid 1x1 transparent PNG binary payload.
     */
    private function fakePngFile(string $name = 'avatar.png'): UploadedFile
    {
        $pngBinary = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='
        );

        return UploadedFile::fake()->createWithContent($name, $pngBinary);
    }

    public function test_customer_staff_and_admin_can_upload_profile_photo(): void
    {
        $roles = ['customer', 'staff', 'admin'];
        $usersById = [];

        foreach ($roles as $role) {
            $user = $this->createUser($role);
            $usersById[$user->id] = $user;
        }

        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('uploadProfilePhoto')
            ->times(count($roles))
            ->withArgs(function (UploadedFile $file, int $userId) use ($usersById) {
                return isset($usersById[$userId]);
            })
            ->andReturnUsing(function (UploadedFile $file, int $userId) {
                return [
                    'url' => "https://res.cloudinary.com/demo/image/upload/v1/canteena/profile-photos/user_{$userId}/photo.png",
                    'public_id' => "canteena/profile-photos/user_{$userId}/photo",
                ];
            });
        $mock->shouldNotReceive('deleteProfilePhoto');
        $this->app->instance(CloudinaryService::class, $mock);

        foreach ($usersById as $user) {
            Sanctum::actingAs($user);

            $expectedUrl = "https://res.cloudinary.com/demo/image/upload/v1/canteena/profile-photos/user_{$user->id}/photo.png";
            $expectedPublicId = "canteena/profile-photos/user_{$user->id}/photo";

            $response = $this->postJson('/api/v1/profile/photo', [
                'photo' => $this->fakePngFile(),
            ]);

            $response->assertStatus(200)
                ->assertJsonPath('success', true)
                ->assertJsonPath('data.user.profile_photo_url', $expectedUrl)
                ->assertJsonMissingPath('data.user.profile_photo_public_id');

            $this->assertDatabaseHas('users', [
                'id' => $user->id,
                'profile_photo_url' => $expectedUrl,
                'profile_photo_public_id' => $expectedPublicId,
            ]);

            // Verify uploaded photo persists across /auth/me and subsequent login
            $this->getJson('/api/v1/auth/me')
                ->assertStatus(200)
                ->assertJsonPath('data.user.profile_photo_url', $expectedUrl);

            $this->postJson('/api/v1/auth/login', [
                'email' => $user->email,
                'password' => 'secret123',
            ])->assertStatus(200)
                ->assertJsonPath('data.user.profile_photo_url', $expectedUrl);
        }
    }

    public function test_replacing_profile_photo_deletes_only_previous_cloudinary_asset_after_db_update(): void
    {
        $user = $this->createUser('customer');
        $user->profile_photo_url = 'https://res.cloudinary.com/demo/image/upload/v1/canteena/profile-photos/user_'.$user->id.'/old.png';
        $user->profile_photo_public_id = 'canteena/profile-photos/user_'.$user->id.'/old';
        $user->save();

        Sanctum::actingAs($user);

        $newUrl = 'https://res.cloudinary.com/demo/image/upload/v2/canteena/profile-photos/user_'.$user->id.'/new.png';
        $newPublicId = 'canteena/profile-photos/user_'.$user->id.'/new';

        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('uploadProfilePhoto')
            ->once()
            ->with(Mockery::type(UploadedFile::class), $user->id)
            ->andReturn([
                'url' => $newUrl,
                'public_id' => $newPublicId,
            ]);
        $mock->shouldReceive('deleteProfilePhoto')
            ->once()
            ->with('canteena/profile-photos/user_'.$user->id.'/old', $user->id)
            ->andReturn(true);
        $this->app->instance(CloudinaryService::class, $mock);

        $response = $this->postJson('/api/v1/profile/photo', [
            'photo' => $this->fakePngFile('new.png'),
        ]);

        $response->assertStatus(200)
            ->assertJsonPath('data.user.profile_photo_url', $newUrl);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'profile_photo_url' => $newUrl,
            'profile_photo_public_id' => $newPublicId,
        ]);
    }

    public function test_failed_upload_preserves_existing_profile_photo_and_does_not_delete_old_asset(): void
    {
        $user = $this->createUser('staff');
        $oldUrl = 'https://res.cloudinary.com/demo/image/upload/v1/canteena/profile-photos/user_'.$user->id.'/existing.png';
        $oldPublicId = 'canteena/profile-photos/user_'.$user->id.'/existing';
        $user->profile_photo_url = $oldUrl;
        $user->profile_photo_public_id = $oldPublicId;
        $user->save();

        Sanctum::actingAs($user);

        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('uploadProfilePhoto')
            ->once()
            ->andThrow(new CloudinaryException('Unable to upload profile photo right now. Please try again later.', 502));
        $mock->shouldNotReceive('deleteProfilePhoto');
        $this->app->instance(CloudinaryService::class, $mock);

        $response = $this->postJson('/api/v1/profile/photo', [
            'photo' => $this->fakePngFile(),
        ]);

        $response->assertStatus(502)
            ->assertJsonPath('success', false);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'profile_photo_url' => $oldUrl,
            'profile_photo_public_id' => $oldPublicId,
        ]);
    }

    public function test_missing_cloudinary_credentials_return_clear_error_without_breaking_other_endpoints(): void
    {
        config([
            'cloudinary.cloud_name' => '',
            'cloudinary.api_key' => '',
            'cloudinary.api_secret' => '',
        ]);

        $user = $this->createUser('customer');
        Sanctum::actingAs($user);

        $response = $this->postJson('/api/v1/profile/photo', [
            'photo' => $this->fakePngFile(),
        ]);

        $response->assertStatus(503)
            ->assertJsonPath('success', false);

        // Unrelated authenticated endpoint still works normally
        $this->getJson('/api/v1/auth/me')->assertStatus(200);
    }

    public function test_user_can_remove_profile_photo_and_restore_default_avatar(): void
    {
        $user = $this->createUser('admin');
        $oldPublicId = 'canteena/profile-photos/user_'.$user->id.'/photo';
        $user->profile_photo_url = 'https://res.cloudinary.com/demo/image/upload/v1/photo.png';
        $user->profile_photo_public_id = $oldPublicId;
        $user->save();

        Sanctum::actingAs($user);

        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('deleteProfilePhoto')
            ->once()
            ->with($oldPublicId, $user->id)
            ->andReturn(true);
        $this->app->instance(CloudinaryService::class, $mock);

        $response = $this->deleteJson('/api/v1/profile/photo');

        $response->assertStatus(200)
            ->assertJsonPath('data.user.profile_photo_url', null);

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'profile_photo_url' => null,
            'profile_photo_public_id' => null,
        ]);
    }

    public function test_invalid_file_types_and_oversized_images_are_rejected(): void
    {
        $user = $this->createUser('customer');
        Sanctum::actingAs($user);

        // Spoofed extension with non-image content
        $spoofed = UploadedFile::fake()->createWithContent('avatar.jpg', 'not really an image');
        $this->postJson('/api/v1/profile/photo', ['photo' => $spoofed])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);

        // Unsupported image type (GIF)
        $gifBinary = "GIF89a\x01\x00\x01\x00\x80\x00\x00\x00\x00\x00\xFF\xFF\xFF!\xF9\x04\x01\x00\x00\x00\x00,\x00\x00\x00\x00\x01\x00\x01\x00\x00\x02\x02D\x01\x00;";
        $gifFile = UploadedFile::fake()->createWithContent('avatar.gif', $gifBinary);
        $this->postJson('/api/v1/profile/photo', ['photo' => $gifFile])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);

        // Oversized (> 5120 KB)
        $oversized = UploadedFile::fake()->create('large.png', 5200, 'image/png');
        $this->postJson('/api/v1/profile/photo', ['photo' => $oversized])
            ->assertStatus(422)
            ->assertJsonValidationErrors(['photo']);
    }

    public function test_valid_image_between_2mb_and_5mb_is_accepted(): void
    {
        $user = $this->createUser('customer');
        Sanctum::actingAs($user);

        $pngBinary = base64_decode(
            'iVBORw0KGgoAAAANSUhEUgAAAAEAAAABCAQAAAC1HAwCAAAAC0lEQVR42mNkYAAAAAYAAjCB0C8AAAAASUVORK5CYII='
        );
        $threeMbPng = UploadedFile::fake()->createWithContent(
            'medium.png',
            $pngBinary.str_repeat("\0", (3 * 1024 * 1024) - strlen($pngBinary))
        );

        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('uploadProfilePhoto')
            ->once()
            ->with(Mockery::type(UploadedFile::class), $user->id)
            ->andReturn([
                'url' => "https://res.cloudinary.com/demo/image/upload/v1/canteena/profile-photos/user_{$user->id}/medium.png",
                'public_id' => "canteena/profile-photos/user_{$user->id}/medium",
            ]);
        $this->app->instance(CloudinaryService::class, $mock);

        $this->postJson('/api/v1/profile/photo', ['photo' => $threeMbPng])
            ->assertStatus(200)
            ->assertJsonPath('success', true);
    }

    public function test_unauthenticated_and_cross_user_tampering_are_blocked(): void
    {
        $this->postJson('/api/v1/profile/photo', [
            'photo' => $this->fakePngFile(),
        ])->assertStatus(401);

        $user = $this->createUser('customer', ['name' => 'Original Name']);
        $otherUser = $this->createUser('customer');
        Sanctum::actingAs($user);

        // Client-submitted URL / public_id / user_id must not alter profile photo fields or another user
        $this->patchJson('/api/v1/profile', [
            'user_id' => $otherUser->id,
            'name' => 'Updated Name',
            'profile_photo_url' => 'https://evil.example/fake.png',
            'profile_photo_public_id' => 'canteena/profile-photos/user_'.$otherUser->id.'/victim',
        ])->assertStatus(200)
            ->assertJsonPath('data.user.name', 'Updated Name')
            ->assertJsonPath('data.user.profile_photo_url', null);

        $this->assertDatabaseHas('users', [
            'id' => $otherUser->id,
            'profile_photo_url' => null,
            'profile_photo_public_id' => null,
        ]);

        // Ownership guard prevents deleting assets outside user's folder
        $service = app(CloudinaryService::class);
        $this->assertFalse($service->isManagedProfileAsset('canteena/profile-photos/user_'.$otherUser->id.'/asset', $user->id));
        $this->assertFalse($service->isManagedProfileAsset('unrelated/folder/asset', $user->id));
        $this->assertTrue($service->isManagedProfileAsset('canteena/profile-photos/user_'.$user->id.'/asset', $user->id));
    }

    public function test_database_save_failure_cleans_up_new_upload_and_preserves_existing_photo(): void
    {
        $user = $this->createUser('customer');
        $oldUrl = 'https://res.cloudinary.com/demo/image/upload/v1/canteena/profile-photos/user_'.$user->id.'/old.png';
        $oldPublicId = 'canteena/profile-photos/user_'.$user->id.'/old';
        $user->profile_photo_url = $oldUrl;
        $user->profile_photo_public_id = $oldPublicId;
        $user->save();

        Sanctum::actingAs($user);

        $newPublicId = 'canteena/profile-photos/user_'.$user->id.'/orphaned';
        $mock = Mockery::mock(CloudinaryService::class);
        $mock->shouldReceive('uploadProfilePhoto')
            ->once()
            ->andReturn([
                'url' => 'https://res.cloudinary.com/demo/image/upload/v2/orphaned.png',
                'public_id' => $newPublicId,
            ]);
        $mock->shouldReceive('deleteProfilePhoto')
            ->once()
            ->with($newPublicId, $user->id)
            ->andReturn(true);
        $this->app->instance(CloudinaryService::class, $mock);

        // Simulate missing column schema error (e.g. unmigrated DB) without mutating production
        Schema::table('users', function ($table) {
            $table->dropColumn('profile_photo_url');
        });

        $response = $this->postJson('/api/v1/profile/photo', [
            'photo' => $this->fakePngFile(),
        ]);

        $response->assertStatus(500)
            ->assertJsonPath('success', false);
        $this->assertStringNotContainsString('SQLSTATE', (string) $response->json('message'));

        $this->assertDatabaseHas('users', [
            'id' => $user->id,
            'profile_photo_public_id' => $oldPublicId,
        ]);
    }
}
