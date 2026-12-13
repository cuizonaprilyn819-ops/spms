<?php

namespace Tests\Feature;

use App\Models\User;
use Database\Seeders\RoleSeeder;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use PHPUnit\Framework\Attributes\DataProvider;
use Tests\TestCase;

class MovUploadTest extends TestCase
{
    use RefreshDatabase;

    protected function setUp(): void
    {
        parent::setUp();
        config(['spms.ai.enabled' => false]);
    }

    #[DataProvider('acceptedMovFiles')]
    public function test_users_can_upload_supported_mov_files(string $filename, string $mimeType): void
    {
        Storage::fake('public');
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('Employee');

        $response = $this
            ->actingAs($user)
            ->post(route('movs.store'), [
                'performance_target_id' => $this->uploadTarget($user)->id,
                'title' => 'Quarterly MOV',
                'description' => 'Evidence for submitted accomplishment.',
                'file' => UploadedFile::fake()->create($filename, 256, $mimeType),
            ]);

        $mov = \App\Models\Mov::firstOrFail();

        $response->assertRedirect(route('movs.show', $mov));
        $this->assertTrue(Storage::disk('public')->exists($mov->file_path));

        $this->assertDatabaseHas('movs', [
            'title' => 'Quarterly MOV',
            'original_name' => $filename,
            'uploaded_by' => $user->id,
        ]);
    }

    public function test_users_can_view_mov_uploads(): void
    {
        Storage::fake('public');
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('Supervisor');

        $this
            ->actingAs($user)
            ->post(route('movs.store'), [
                'performance_target_id' => $this->uploadTarget($user)->id,
                'title' => 'Monitoring Photo',
                'file' => UploadedFile::fake()->create('monitoring.jpg', 256, 'image/jpeg'),
            ]);

        $response = $this
            ->actingAs($user)
            ->get(route('movs.index'));

        $response->assertOk();
        $response->assertSee('Monitoring Photo');
    }

    #[DataProvider('rejectedMovFiles')]
    public function test_unsupported_mov_file_types_are_rejected(string $filename, string $mimeType): void
    {
        Storage::fake('public');
        $this->seed(RoleSeeder::class);

        $user = User::factory()->create();
        $user->assignRole('Employee');

        $response = $this
            ->actingAs($user)
            ->post(route('movs.store'), [
                'performance_target_id' => $this->uploadTarget($user)->id,
                'title' => 'Invalid MOV',
                'file' => UploadedFile::fake()->create($filename, 12, $mimeType),
            ]);

        $response->assertSessionHasErrors('file');
        $this->assertDatabaseCount('movs', 0);
    }

    private function uploadTarget(User $user)
    {
        $report = \App\Models\Ipcr::factoryLike()->create(['employee' => $user, 'prepared_by_user' => $user]);
        return \App\Models\PerformanceTarget::factoryLike()->create(['targetable' => $report]);
    }

    public static function acceptedMovFiles(): array
    {
        return [
            'jpg' => ['evidence.jpg', 'image/jpeg'],
            'jpeg' => ['evidence.jpeg', 'image/jpeg'],
            'png' => ['evidence.png', 'image/png'],
            'webp' => ['evidence.webp', 'image/webp'],
        ];
    }

    public static function rejectedMovFiles(): array
    {
        return [
            'pdf' => ['evidence.pdf', 'application/pdf'],
            'docx' => ['evidence.docx', 'application/vnd.openxmlformats-officedocument.wordprocessingml.document'],
            'xlsx' => ['evidence.xlsx', 'application/vnd.openxmlformats-officedocument.spreadsheetml.sheet'],
            'gif' => ['evidence.gif', 'image/gif'],
            'svg' => ['evidence.svg', 'image/svg+xml'],
            'renamed pdf' => ['evidence.png', 'application/pdf'],
        ];
    }
}
