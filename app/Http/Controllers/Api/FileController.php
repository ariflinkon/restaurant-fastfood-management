<?php

namespace App\Http\Controllers\Api;

use App\Exceptions\Refused;
use App\Http\Controllers\Controller;
use App\Models\File;
use App\Models\Member;
use App\Support\Audits;
use App\Support\Picture;
use App\Support\Tenant;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Http\Response;

/** Pictures. All lie sealed on the server. Dishes and the payment code are for guests too; receipts, packed orders and papers only for those who work with them. */
class FileController extends Controller
{
    /** What a picture can belong to, and the right it needs; an empty right: everybody who works here. */
    private const SUBJECTS = ['item' => 'menu', 'pay' => 'menu', 'purchase' => 'stock', 'order' => '', 'loss' => 'platforms', 'paper' => 'money'];

    public const OPEN = ['item', 'pay'];

    public function store(Request $request): JsonResponse
    {
        $data = $request->validate(['uuid' => 'required|uuid', 'subject' => 'required|in:'.implode(',', array_keys(self::SUBJECTS)), 'of' => 'required|uuid', 'picture' => 'required|file|max:8192']);
        self::may(Tenant::member(), $data['subject']) || throw new Refused('NOT_ALLOWED', 'এই কাজের অনুমতি আপনার নেই।', 'You are not allowed to do that.', 403);
        if ($there = File::withoutGlobalScopes()->where('uuid', $data['uuid'])->first()) {
            abort_unless($there->shop_id === Tenant::id(), 409);

            return response()->json(['ok' => true]);                 // sent twice by a phone with a bad line
        }
        $room = Tenant::shop()->allows('storage_gb');
        if ($room !== null && File::sum('bytes') >= $room * 1024 ** 3) {
            throw new Refused('ROOM', 'ছবি রাখার জায়গা শেষ। বড় প্যাকেজ নিন।', 'The room for pictures is used up. Take a bigger package.', 402);
        }
        $file = new File(['uuid' => $data['uuid'], 'subject' => $data['subject'], 'subject_uuid' => $data['of'], 'member_id' => Tenant::member()->id]);
        $file->shop_id = Tenant::id();
        $file->bytes = Picture::lock((string) $request->file('picture')->get(), $file->path(), $data['subject'] === 'item' ? 900 : 1600);
        $file->save();

        return response()->json(['ok' => true]);
    }

    public function show(string $uuid): Response
    {
        $file = File::where('uuid', $uuid)->firstOrFail();
        in_array($file->subject, self::OPEN, true) || self::may(Tenant::member(), $file->subject) || throw new Refused('NOT_ALLOWED', 'এই ছবি দেখার অনুমতি নেই।', 'You may not see this picture.', 403);

        return response(Picture::unlock($file->path()), 200, ['Content-Type' => 'image/jpeg', 'Cache-Control' => 'private, max-age=604800', 'X-Content-Type-Options' => 'nosniff']);
    }

    private static function may(Member $m, string $subject): bool
    {
        return self::SUBJECTS[$subject] === '' || $m->can(self::SUBJECTS[$subject]);
    }

    public function logo(Request $request): JsonResponse
    {
        Tenant::member()->hasRole('owner') || throw new Refused('NOT_ALLOWED', 'লোগো শুধু মালিক বদলাতে পারেন।', 'Only the owner can change the logo.', 403);
        $request->validate(['picture' => 'nullable|file|max:4096']);
        $shop = Tenant::shop();
        $shop->update(['logo' => $request->hasFile('picture') ? "shops/$shop->uuid/".Picture::keep((string) $request->file('picture')->get(), "shops/$shop->uuid", 600) : null]);
        Audits::note('shop.logo');

        return response()->json(['ok' => true]);
    }
}
