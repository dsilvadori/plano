<?php

namespace App\Http\Controllers;

use App\Http\Requests\CommunityProfileUpdateRequest;
use Illuminate\Http\RedirectResponse;
use Illuminate\Support\Facades\Storage;

class CommunityProfileController extends Controller
{
    public function update(CommunityProfileUpdateRequest $request): RedirectResponse
    {
        $profile = $request->user()->communityProfile();
        $data = $request->safe()->except(['avatar', 'remove_avatar']);

        if ($request->hasFile('avatar')) {
            $newPath = $request->file('avatar')->store('avatars', 'public');
            $this->deleteAvatar($profile->avatar_path);
            $data['avatar_path'] = $newPath;
        } elseif ($request->boolean('remove_avatar')) {
            $this->deleteAvatar($profile->avatar_path);
            $data['avatar_path'] = null;
        }

        $profile->fill($data)->save();

        return redirect()
            ->route('profile.edit')
            ->with('status', 'community-profile-updated');
    }

    protected function deleteAvatar(?string $path): void
    {
        if ($path && str_starts_with($path, 'avatars/')) {
            Storage::disk('public')->delete($path);
        }
    }
}
