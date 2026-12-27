<?php

namespace App\Http\Controllers\Admin;

use App\Http\Controllers\Controller;
use App\Models\AiImage;
use Illuminate\Support\Facades\Storage;
use Symfony\Component\HttpFoundation\Response;

/** A finished poster, for the team member who asked for it and for admins. */
class AiImageController extends Controller
{
    public function show(AiImage $image): Response
    {
        $user = auth()->user();
        abort_unless($user?->is_active, 403);
        abort_unless($image->user_id === $user->id || $user->isAdmin(), 403);
        abort_unless($image->status === AiImage::DONE && $image->path && Storage::exists($image->path), 404);

        return Storage::response($image->path, "poster-{$image->id}.png", [
            'Content-Type' => 'image/png',
            'Cache-Control' => 'private, max-age=86400',
        ]);
    }
}
