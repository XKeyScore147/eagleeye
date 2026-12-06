<?php

namespace App\Http\Controllers\Api\V1;

use App\Http\Controllers\Controller;
use App\Models\UserIdDocument;
use App\Services\Accounts\ApplicationService;
use App\Support\ApiError;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Storage;

class ApplicationController extends Controller
{
    public function __construct(private readonly ApplicationService $applications) {}

    public function show(Request $request)
    {
        return response()->json($this->applications->presentForUser($request->user()));
    }

    public function update(Request $request)
    {
        $data = $request->validate([
            'id_type' => ['sometimes', 'string', 'max:40'],
            'id_number' => ['sometimes', 'nullable', 'string', 'max:40'],
            'intended_use' => ['sometimes', 'string', 'max:1000'],
            'name' => ['sometimes', 'string', 'min:2', 'max:120'],
        ]);
        if (isset($data['name'])) {
            if (! $this->applications->editable($request->user())) {
                throw new ApiError('application_locked', 'Your application cannot be edited right now.', 409);
            }
            $request->user()->update(['name' => $data['name']]);
            unset($data['name']);
        }
        $this->applications->updateDetails($request->user(), $data);

        return response()->json($this->applications->presentForUser($request->user()->fresh()));
    }

    public function uploadDocument(Request $request)
    {
        $request->validate([
            'document' => ['required', 'file', 'max:'.config('eagleeye.documents.max_kb'), 'mimes:'.implode(',', config('eagleeye.documents.mimes'))],
            'side' => ['nullable', 'in:front,back,other'],
        ], ['document.mimes' => 'Upload a JPG, PNG, HEIC or PDF file.', 'document.max' => 'The file must be '.(int) (config('eagleeye.documents.max_kb') / 1024).' MB or smaller.']);
        $doc = $this->applications->uploadDocument($request->user(), $request->file('document'), $request->input('side', 'front'));

        return response()->json(['document' => ['id' => $doc->id, 'side' => $doc->side, 'name' => $doc->original_name, 'size_bytes' => $doc->size_bytes]], 201);
    }

    public function deleteDocument(Request $request, int $id)
    {
        if (! $this->applications->editable($request->user())) {
            throw new ApiError('application_locked', 'Your application cannot be edited right now.', 409);
        }
        $doc = UserIdDocument::where('user_id', $request->user()->id)->whereNull('superseded_at')->findOrFail($id);
        Storage::disk($doc->disk)->delete($doc->path);
        $doc->update(['superseded_at' => now()]);

        return response()->noContent();
    }

    public function submit(Request $request)
    {
        $user = $this->applications->submit($request->user());

        return response()->json($this->applications->presentForUser($user));
    }
}
