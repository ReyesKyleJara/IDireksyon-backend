<?php

namespace App\Http\Controllers\Api;

use App\Http\Controllers\Controller;
use App\Models\User;
use App\Models\Barangay;
use App\Services\CatalogResidentReferences;
use Illuminate\Http\JsonResponse;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Hash;
use Illuminate\Validation\Rule;
use Illuminate\Validation\ValidationException;

class ResidentAuthController extends Controller
{
    private function phone(string $value): string
    {
        $value = preg_replace('/[\s()-]/', '', $value);

        return str_starts_with($value, '09')
            ? '+63'.substr($value, 1)
            : $value;
    }

    public function register(Request $request): JsonResponse
    {
        $request->merge([
            'email' => is_string($request->email)
                ? strtolower(trim($request->email))
                : $request->email,

            'phone' => is_string($request->phone)
                ? $this->phone($request->phone)
                : $request->phone,
        ]);

        $data = $request->validate([
            'email_verification_token' => ['required_with:email', 'nullable', 'string', 'size:64'],
            'email' => [
                'nullable',
                'required_without:phone',
                'prohibits:phone',
                'email',
                'max:255',
                'unique:users,email',
            ],

            'phone' => [
                'nullable',
                'required_without:email',
                'prohibits:email',
                'regex:/^\+639\d{9}$/',
                'unique:users,phone',
            ],

            'password' => [
                'required',
                'string',
                'min:8',
                'max:128',
                'confirmed',
            ],

            'terms_accepted' => [
                'accepted',
            ],
        ]);

        return DB::transaction(function () use ($data) {
            if (! empty($data['email'])) {
                app(\App\Services\SignupEmailVerification::class)->consume($data['email'], $data['email_verification_token']);
            }
            $user = User::create(
                collect($data)
                    ->only([
                        'email',
                        'phone',
                        'password',
                    ])
                    ->all()
            );

            if (! empty($data['email'])) {
                $user->forceFill(['email_verified_at' => now()])->save();
            }

            return $this->session($user, 201);
        });
    }

    public function login(Request $request): JsonResponse
    {
        $data = $request->validate([
            'identifier' => [
                'required',
                'string',
                'max:255',
            ],
            'password' => [
                'required',
                'string',
                'max:128',
            ],
        ]);

        $identifier = strtolower(trim($data['identifier']));

        $user = str_contains($identifier, '@')
            ? User::where('email', $identifier)->first()
            : User::where(
                'phone',
                $this->phone($identifier)
            )->first();

        if (
            ! $user ||
            ! Hash::check($data['password'], $user->password) ||
            ! $user->is_active ||
            $user->role !== 'resident'
        ) {
            throw ValidationException::withMessages([
                'identifier' => 'The provided credentials are incorrect.',
            ]);
        }

        return $this->session($user);
    }

    private function session(
        User $user,
        int $status = 200
    ): JsonResponse {
        return response()->json([
            'user' => $this->profile($user),
            'token' => $user
                ->createToken(
                    'resident-app',
                    ['resident'],
                    now()->addDays(30)
                )
                ->plainTextToken,
        ], $status);
    }

    public function me(Request $request): JsonResponse
    {
        abort_unless(
            $request->user()->is_active &&
            $request->user()->role === 'resident',
            403
        );

        return response()->json([
            'user' => $this->profile($request->user()),
        ]);
    }

    private function profile(User $user): array
    {
        $profile = $user->only([
            'id',
            'name',
            'email',
            'phone',
            'date_of_birth',
            'barangay_id',
            'profile_setup_completed_at',
        ]);
        $profile['barangay_name'] = $user->barangay_id === null
            ? null : Barangay::whereKey($user->barangay_id)->value('name');
        // Preserve the response keys, but never return the legacy JSON snapshot.
        $profile['owned_ids'] = $user->ownedGovernmentIds()->orderBy('government_ids.name')
            ->pluck('government_ids.name')->all();
        $profile['owned_documents'] = $user->ownedDocuments()->orderBy('documents.name')
            ->pluck('documents.name')->all();

        return $profile;
    }

    public function setup(Request $request): JsonResponse
    {
        $user = $request->user();

        abort_unless(
            $user->is_active &&
            $user->role === 'resident',
            403
        );

        return CatalogResidentReferences::transaction(function () use ($user, $request) {
            $data = $request->validate([
                'name' => [
                    'required',
                    'string',
                    'max:255',
                ],

                'date_of_birth' => [
                    'required',
                    'date',
                    'before:today',
                ],

                'barangay_id' => [
                    'required',
                    'integer',
                    'exists:barangays,id',
                ],

                'government_id_ids' => [
                    'present',
                    'array',
                ],

                'government_id_ids.*' => [
                    'integer',
                    'distinct',
                    'exists:government_ids,id',
                ],

                'document_ids' => [
                    'present',
                    'array',
                ],

                'document_ids.*' => [
                    'integer',
                    'distinct',
                    'exists:documents,id',
                ],
            ]);

            /*
             * Save the resident's basic profile details.
             */
            User::whereKey($user->id)->lockForUpdate()->firstOrFail();
            $user->fill([
                'name' => trim($data['name']),
                'date_of_birth' => $data['date_of_birth'],
                'barangay_id' => $data['barangay_id'],
            ])->save();

            /*
             * Save the resident's current inventory.
             */
            // Items saved for a hidden record are kept, so they return when it is shown again.
            \App\Support\ResidentVisibility::syncOwned($user->ownedGovernmentIds(), $data['government_id_ids'], 'government_id');
            \App\Support\ResidentVisibility::syncOwned($user->ownedDocuments(), $data['document_ids'], 'document');
            \App\Models\ResidentJourney::discardUnavailableInventoryDecisions($user);

            /*
             * Keep the legacy JSON fields synchronized temporarily.
             * They are no longer the source of truth.
             */
            $user->forceFill([
                'owned_ids' => $user
                    ->ownedGovernmentIds()
                    ->orderBy('government_ids.name')
                    ->pluck('government_ids.name')
                    ->values()
                    ->all(),

                'owned_documents' => $user
                    ->ownedDocuments()
                    ->orderBy('documents.name')
                    ->pluck('documents.name')
                    ->values()
                    ->all(),

                'profile_setup_completed_at' => now(),
            ])->save();

            return response()->json([
                'user' => $this->profile($user->fresh()),
            ]);
        });
    }

    public function logout(Request $request): JsonResponse
    {
        $request->user()
            ->currentAccessToken()
            ->delete();

        return response()->json([
            'message' => 'Logged out.',
        ]);
    }

    public function updateAccount(
        Request $request
    ): JsonResponse {
        $user = $request->user();

        abort_unless(
            $user->is_active &&
            $user->role === 'resident',
            403
        );

        $contact = $user->email !== null
            ? 'email'
            : 'phone';

        $value = $request->input($contact);

        $request->merge([
            'name' => is_string($request->name)
                ? trim($request->name)
                : $request->name,

            $contact => is_string($value)
                ? (
                    $contact === 'email'
                        ? strtolower(trim($value))
                        : $this->phone($value)
                )
                : $value,
        ]);

        $data = $request->validate([
            'barangay_id' => ['sometimes', 'required', 'integer', 'exists:barangays,id'],
            'date_of_birth' => ['sometimes', 'required', 'date_format:Y-m-d', 'before:today'],
            'name' => [
                'required',
                'string',
                'max:255',
            ],

            $contact => [
                'required',
                'string',
                'max:255',
                $contact === 'email'
                    ? 'email'
                    : 'regex:/^\+639\d{9}$/',

                Rule::unique('users', $contact)
                    ->ignore($user->id),
            ],
        ]);

        if (
            $contact === 'email' &&
            $data['email'] !== $user->email
        ) {
            $user->email_verified_at = null;
        }

        $user->fill($data)->save();

        return response()->json([
            'user' => $this->profile($user),
        ]);
    }

    public function updatePassword(
        Request $request
    ): JsonResponse {
        $user = $request->user();

        abort_unless(
            $user->is_active &&
            $user->role === 'resident',
            403
        );

        $data = $request->validate([
            'current_password' => [
                'required',
                'string',
                'max:128',
            ],

            'password' => [
                'required',
                'string',
                'min:8',
                'max:128',
                'confirmed',
                'different:current_password',
            ],
        ]);

        if (
            ! Hash::check(
                $data['current_password'],
                $user->password
            )
        ) {
            throw ValidationException::withMessages([
                'current_password' =>
                    'Your current password is incorrect.',
            ]);
        }

        $user->forceFill([
            'password' => Hash::make(
                $data['password']
            ),
        ])->save();

        return response()->json([
            'message' => 'Password updated.',
        ]);
    }

    public function destroyAccount(
        Request $request
    ): JsonResponse {
        $user = $request->user();

        abort_unless(
            $user->is_active &&
            $user->role === 'resident',
            403
        );

        $data = $request->validate([
            'password' => [
                'required',
                'string',
                'max:128',
            ],
        ]);

        if (
            ! Hash::check(
                $data['password'],
                $user->password
            )
        ) {
            throw ValidationException::withMessages([
                'password' =>
                    'Your password is incorrect.',
            ]);
        }

        // Saved IDs and documents cascade with the user row; tokens,
        // sessions and email-keyed records have no foreign key to users.
        DB::transaction(function () use ($user) {
            $user->tokens()->delete();

            DB::table('sessions')
                ->where('user_id', $user->id)
                ->delete();

            if ($user->email !== null) {
                DB::table('password_reset_tokens')
                    ->where('email', $user->email)
                    ->delete();

                DB::table('signup_email_verifications')
                    ->where('email', $user->email)
                    ->delete();
            }

            $user->delete();
        });

        return response()->json([
            'message' => 'Account deleted.',
        ]);
    }
}
