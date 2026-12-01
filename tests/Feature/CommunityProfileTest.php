<?php

namespace Tests\Feature;

use App\Models\User;
use App\Models\UserProfile;
use Illuminate\Foundation\Testing\RefreshDatabase;
use Illuminate\Http\UploadedFile;
use Illuminate\Support\Facades\Storage;
use Tests\TestCase;

class CommunityProfileTest extends TestCase
{
    use RefreshDatabase;

    protected function validPayload(array $overrides = []): array
    {
        return array_merge([
            'username' => 'maria.estuda',
            'display_name' => 'Maria',
            'headline' => 'Rumo à aprovação',
            'bio' => 'Estudo 3h por dia.',
            'city' => 'Contagem',
            'state' => 'MG',
            'target_exam' => 'Assistente Administrativo',
            'study_area' => 'Administrativa',
            'instagram' => '@maria.estuda',
            'is_public' => '1',
            'show_stats' => '1',
        ], $overrides);
    }

    /** PNG válido gerado sem a extensão GD. */
    protected function png(int $width, int $height): string
    {
        $chunk = fn (string $type, string $data) => pack('N', strlen($data)).$type.$data.pack('N', crc32($type.$data));
        $raw = str_repeat("\0".str_repeat("\x33\x99\xff", $width), $height);

        return "\x89PNG\r\n\x1a\n"
            .$chunk('IHDR', pack('NNCCCCC', $width, $height, 8, 2, 0, 0, 0))
            .$chunk('IDAT', gzcompress($raw))
            .$chunk('IEND', '');
    }

    public function test_profile_page_creates_private_community_profile_with_suggested_username(): void
    {
        $user = User::factory()->create(['name' => 'João da Silva', 'role' => 'student']);

        $this->actingAs($user)->get(route('profile.edit'))
            ->assertOk()
            ->assertSee('Perfil na comunidade');

        $profile = $user->fresh()->profile;
        $this->assertSame('joao.da.silva', $profile->username);
        $this->assertFalse($profile->is_public);
    }

    public function test_suggested_usernames_are_unique(): void
    {
        $first = User::factory()->create(['name' => 'Ana Lima']);
        $second = User::factory()->create(['name' => 'Ana Lima']);

        $this->assertSame('ana.lima', $first->communityProfile()->username);
        $this->assertSame('ana.lima2', $second->communityProfile()->username);
    }

    public function test_student_updates_community_profile_with_avatar(): void
    {
        Storage::fake('public');
        $user = User::factory()->create(['role' => 'student']);

        $this->actingAs($user)
            ->patch(route('profile.community.update'), $this->validPayload([
                'avatar' => UploadedFile::fake()->createWithContent('foto.png', $this->png(80, 80)),
            ]))
            ->assertRedirect(route('profile.edit'))
            ->assertSessionHasNoErrors();

        $profile = $user->fresh()->profile;
        $this->assertSame('maria.estuda', $profile->username);
        $this->assertSame('maria.estuda', $profile->instagram);
        $this->assertTrue($profile->is_public);
        Storage::disk('public')->assertExists($profile->avatar_path);

        $this->actingAs($user)->get(route('public-storage.show', $profile->avatar_path))->assertOk();
    }

    public function test_username_validation_rejects_reserved_taken_and_invalid_names(): void
    {
        $other = User::factory()->create();
        $other->communityProfile()->update(['username' => 'ocupado']);
        $user = User::factory()->create(['role' => 'student']);

        foreach (['admin', 'ocupado', 'ab', 'Nome Com Espaço', 'a..b', '.inicio'] as $username) {
            $this->actingAs($user)
                ->patch(route('profile.community.update'), $this->validPayload(['username' => $username]))
                ->assertSessionHasErrors('username');
        }
    }

    public function test_private_profile_is_hidden_from_other_students_but_visible_to_owner(): void
    {
        $owner = User::factory()->create(['role' => 'student']);
        $profile = $owner->communityProfile();
        $visitor = User::factory()->create(['role' => 'student']);

        $this->actingAs($visitor)->get(route('community.show', $profile))->assertNotFound();
        $this->actingAs($owner)->get(route('community.show', $profile))->assertOk()->assertSee('privado');
        $this->actingAs($visitor)->get(route('community.index'))->assertOk()->assertDontSee('@'.$profile->username);
    }

    public function test_public_profile_appears_in_directory_and_can_be_followed(): void
    {
        $owner = User::factory()->create(['role' => 'student']);
        $owner->communityProfile()->update(['username' => 'carla.pm', 'is_public' => true, 'target_exam' => 'PM-SP', 'state' => 'SP']);
        $profile = $owner->profile->fresh();
        $visitor = User::factory()->create(['role' => 'student']);

        $this->actingAs($visitor)->get(route('community.index', ['q' => 'PM-SP']))
            ->assertOk()
            ->assertSee('@carla.pm');

        $this->actingAs($visitor)->get(route('community.index', ['uf' => 'RJ']))
            ->assertDontSee('@carla.pm');

        $this->actingAs($visitor)->post(route('community.follow', $profile))->assertRedirect();
        $this->assertTrue($visitor->isFollowing($owner));
        $this->assertSame(1, $owner->followers()->count());

        $this->actingAs($visitor)->get(route('community.show', $profile))
            ->assertOk()
            ->assertSee('Deixar de seguir');

        $this->actingAs($visitor)->delete(route('community.unfollow', $profile))->assertRedirect();
        $this->assertFalse($visitor->isFollowing($owner));
    }

    public function test_cannot_follow_yourself_or_a_private_profile(): void
    {
        $user = User::factory()->create(['role' => 'student']);
        $user->communityProfile()->update(['is_public' => true]);

        $this->actingAs($user)->post(route('community.follow', $user->profile->fresh()))->assertStatus(422);

        $private = User::factory()->create()->communityProfile();
        $this->actingAs($user)->post(route('community.follow', $private))->assertNotFound();
    }

    public function test_stats_are_hidden_when_member_opts_out(): void
    {
        $owner = User::factory()->create(['role' => 'student']);
        $owner->communityProfile()->update(['is_public' => true, 'show_stats' => false]);
        $visitor = User::factory()->create(['role' => 'student']);

        $this->actingAs($visitor)->get(route('community.show', $owner->profile->fresh()))
            ->assertOk()
            ->assertSee('preferiu não mostrar o desempenho')
            ->assertDontSee('Questões resolvidas');
    }

    public function test_reserved_names_are_never_suggested(): void
    {
        $user = User::factory()->create(['name' => 'Admin']);

        $this->assertNotSame('admin', $user->communityProfile()->username);
        $this->assertMatchesRegularExpression(UserProfile::USERNAME_PATTERN, $user->profile->username);
    }
}
