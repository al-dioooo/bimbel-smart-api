<?php

namespace App\Http\Controllers;

use App\Http\Requests\UpdateProfileRequest;
use App\Models\User;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;
use Laravel\Sanctum\PersonalAccessToken;

class AuthController extends Controller
{
    public function login(Request $request)
    {
        // UC-01 3a.
        $request->validate([
            'identifier' => ['required', 'string'],
            'password' => ['required', 'string'],
        ], [
            'identifier.required' => 'Username dan password tidak boleh kosong.',
            'password.required' => 'Username dan password tidak boleh kosong.',
        ]);

        $identifier = $request->identifier;

        // Try matching by email first, then username
        $user = User::where('email', $identifier)
            ->orWhere('username', $identifier)
            ->first();

        if (! $user || ! Hash::check($request->password, $user->password)) {
            return response()->json([
                'message' => 'Username atau password salah.', // UC-01 4a, REQ-007
            ], 401);
        }

        // If mentor, validate mentor profile
        if ($user->isMentor() && ! $user->mentor) {
            return response()->json([
                'message' => 'Profil mentor belum lengkap. Hubungi admin.',
            ], 403);
        }

        // Each device keeps its own token, so logging in here does not end the
        // session on another device. Only tokens already past the idle
        // timeout go, so the table does not grow with every login.
        $this->pruneIdleTokens($user);

        $token = $user->createToken('auth_token')->plainTextToken;

        return response()->json([
            'message' => 'Login berhasil.',
            'data' => [
                'token' => $token,
                'user' => $user->load('mentor'),
            ],
        ]);
    }

    /**
     * REQ-009 / REQ-010: revoke the token on the server.
     *
     * The route sits outside auth:sanctum (logging out without a token keeps
     * answering 200), so the default guard knew no user and nothing was ever
     * deleted (D12). Resolve the user through the sanctum guard instead.
     */
    public function logout(Request $request)
    {
        $token = $request->user('sanctum')?->currentAccessToken();

        if ($token instanceof PersonalAccessToken) {
            $token->delete();
        }

        return response()->json(['message' => 'Anda telah berhasil logout.']); // UC-02 4a
    }

    public function updateProfile(UpdateProfileRequest $request)
    {
        $user = $request->user();
        $data = $request->validated();

        // An empty password means "keep the current one".
        $changesPassword = filled($data['password'] ?? null);
        if (! $changesPassword) {
            unset($data['password']);
        }

        $user->update($data);

        // A new password signs the user out on their other devices, so a
        // session opened with the old password does not outlive it. This
        // device stays logged in.
        if ($changesPassword) {
            $current = $user->currentAccessToken();

            $user->tokens()
                ->when($current instanceof PersonalAccessToken, fn ($query) => $query->whereKeyNot($current->getKey()))
                ->delete();
        }

        return response()->json([
            'message' => 'Profil berhasil diperbarui.',
        ]);
    }

    /**
     * Delete this user's tokens that have been idle longer than the timeout.
     * They would be refused and deleted on their next use anyway (see
     * AppServiceProvider::expireIdleToken); this clears the ones from devices
     * that never come back. Same boundary: exactly the timeout is still active.
     */
    private function pruneIdleTokens(User $user): void
    {
        $minutes = (int) config('sanctum.idle_timeout');

        if ($minutes <= 0) {
            return;
        }

        $cutoff = now()->startOfSecond()->subMinutes($minutes);

        $user->tokens()
            ->where(fn ($query) => $query
                ->where('last_used_at', '<', $cutoff)
                ->orWhere(fn ($query) => $query->whereNull('last_used_at')->where('created_at', '<', $cutoff)))
            ->delete();
    }

    public function me(Request $request)
    {
        return response()->json([
            'message' => 'Data pengguna berhasil diambil.',
            'data' => $request->user()->load('mentor'),
        ]);
    }
}
