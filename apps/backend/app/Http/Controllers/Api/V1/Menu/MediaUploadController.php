<?php

namespace App\Http\Controllers\Api\V1\Menu;

use App\Http\Controllers\Controller;
use App\Support\MenuImageUrl;
use App\Support\MenuMediaStorage;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;
use Illuminate\Support\Str;

class MediaUploadController extends Controller
{
    /**
     * Upload a menu image (category or item) to S3 or local public disk.
     * Stores under tenants/{tenant_id}/menu/{uuid}.{ext}
     */
    public function upload(Request $request): JsonResponse
    {
        $request->validate([
            'image' => ['required', 'file', 'image', 'max:5120', 'mimes:jpg,jpeg,png,webp'],
        ]);

        $user = $request->user();
        $file = $request->file('image');
        $ext = strtolower($file->getClientOriginalExtension() ?: 'jpg');
        if (! in_array($ext, ['jpg', 'jpeg', 'png', 'webp'], true)) {
            $ext = 'jpg';
        }
        $path = "tenants/{$user->tenant_id}/menu/" . Str::uuid() . ".{$ext}";

        $disk = MenuMediaStorage::disk();

        // S3 buckets with ACLs disabled (Object Ownership: Bucket owner enforced) reject
        // public-read ACLs. Use bucket policy for public GetObject on menu prefixes if needed.
        Storage::disk($disk)->put($path, file_get_contents($file->getRealPath()));

        $url = Storage::disk($disk)->url($path);

        return response()->json([
            'path' => $path,
            'url'  => $url,
        ], 201);
    }

    /**
     * Delete a previously uploaded image.
     */
    public function delete(Request $request): JsonResponse
    {
        $request->validate([
            'path' => ['required', 'string'],
        ]);

        $user = $request->user();
        $path = MenuImageUrl::normalizeToStorageKey((string) $user->tenant_id, (string) $request->input('path'));

        if ($path === null) {
            return response()->json(['message' => 'Invalid or unrecognized image path.'], 422);
        }

        $disk = MenuMediaStorage::disk();
        Storage::disk($disk)->delete($path);

        return response()->json(['message' => 'Deleted.']);
    }
}
