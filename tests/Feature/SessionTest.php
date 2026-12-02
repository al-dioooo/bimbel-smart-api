<?php

use Illuminate\Foundation\Testing\RefreshDatabase;
use Laravel\Sanctum\PersonalAccessToken;
use Tests\Support\BimbelFixture;

uses(RefreshDatabase::class);

beforeEach(function () {
    $this->f = BimbelFixture::make();

    $this->login = fn () => $this->postJson('/api/login', ['identifier' => 'budi', 'password' => BimbelFixture::PASSWORD])->json('data.token');
    // A real bearer request; guards are reset so no user is cached between calls.
    $this->call = function (string $method, string $uri, ?string $token, array $data = []) {
        app('auth')->forgetGuards();

        return $this->json($method, $uri, $data, $token ? ['Authorization' => "Bearer $token"] : []);
    };
});

describe('logout (D12)', function () {
    test('logout revokes the token, so it no longer opens anything (REQ-010, REQ-017)', function () {
        $token = ($this->login)();
        ($this->call)('GET', '/api/me', $token)->assertOk();

        ($this->call)('POST', '/api/logout', $token)->assertOk();

        expect(PersonalAccessToken::count())->toBe(0);
        ($this->call)('GET', '/api/me', $token)->assertUnauthorized();
        ($this->call)('GET', '/api/jadwal', $token)->assertUnauthorized();
    });

    test('logout without a token still answers 200 (unchanged)', function () {
        ($this->call)('POST', '/api/logout', null)->assertOk();
    });
});

describe('idle timeout (D14, REQ-016)', function () {
    test('a token unused for up to 30 minutes still works', function (int $minutes) {
        $token = ($this->login)();

        $this->travel($minutes)->minutes();

        ($this->call)('GET', '/api/me', $token)->assertOk();
    })->with([29, 30]);

    test('a token unused for 31 minutes is rejected and deleted', function () {
        $token = ($this->login)();

        $this->travel(31)->minutes();

        ($this->call)('GET', '/api/me', $token)->assertUnauthorized();
        expect(PersonalAccessToken::count())->toBe(0);
    });

    test('30 minutes and one second is already too long', function () {
        $token = ($this->login)();

        $this->travel(30 * 60 + 1)->seconds();

        ($this->call)('GET', '/api/me', $token)->assertUnauthorized();
    });

    test('every request restarts the idle clock', function () {
        $token = ($this->login)();

        $this->travel(20)->minutes();
        ($this->call)('GET', '/api/me', $token)->assertOk();

        $this->travel(25)->minutes(); // 45 minutes after login, 25 after the last use
        ($this->call)('GET', '/api/me', $token)->assertOk();
    });

    test('the timeout is configurable and 0 turns it off', function () {
        config(['sanctum.idle_timeout' => 0]);
        $token = ($this->login)();

        $this->travel(1)->days();

        ($this->call)('GET', '/api/me', $token)->assertOk();
    });
});

describe('several devices at once', function () {
    test('logging in on a second device keeps the first one logged in', function () {
        $pc = ($this->login)();
        $phone = ($this->login)();

        expect($phone)->not->toBe($pc);
        ($this->call)('GET', '/api/me', $pc)->assertOk();
        ($this->call)('GET', '/api/me', $phone)->assertOk();
        expect(PersonalAccessToken::count())->toBe(2);
    });

    test('logging out on one device leaves the other logged in (REQ-010)', function () {
        $pc = ($this->login)();
        $phone = ($this->login)();

        ($this->call)('POST', '/api/logout', $phone)->assertOk();

        ($this->call)('GET', '/api/me', $phone)->assertUnauthorized();
        ($this->call)('GET', '/api/me', $pc)->assertOk();
    });

    test('each device has its own idle clock (REQ-016)', function () {
        $pc = ($this->login)();
        $this->travel(20)->minutes();
        $phone = ($this->login)();

        $this->travel(11)->minutes(); // the PC has been idle 31 minutes, the phone 11

        ($this->call)('GET', '/api/me', $pc)->assertUnauthorized();
        ($this->call)('GET', '/api/me', $phone)->assertOk();
    });
});

describe('a new login clears tokens past the idle timeout', function () {
    test('a token idle for 31 minutes is deleted without being used again', function () {
        $abandoned = ($this->login)();
        $this->travel(20)->minutes();
        $active = ($this->login)();
        $this->travel(11)->minutes();

        ($this->login)();

        expect(PersonalAccessToken::findToken($abandoned))->toBeNull()
            ->and(PersonalAccessToken::findToken($active))->not->toBeNull();
    });

    test('a token idle for exactly 30 minutes is kept', function () {
        $pc = ($this->login)();
        $this->travel(30)->minutes();

        ($this->login)();

        expect(PersonalAccessToken::findToken($pc))->not->toBeNull();
        ($this->call)('GET', '/api/me', $pc)->assertOk();
    });

    test('idle time counts from the last use, not from the login', function () {
        $pc = ($this->login)();
        $this->travel(10)->minutes();
        ($this->call)('GET', '/api/me', $pc)->assertOk();
        $this->travel(25)->minutes(); // 35 minutes after login, 25 after the last use

        ($this->login)();

        ($this->call)('GET', '/api/me', $pc)->assertOk();
    });

    test('another user\'s tokens are left alone', function () {
        $admin = $this->postJson('/api/login', ['identifier' => 'admin', 'password' => BimbelFixture::PASSWORD])->json('data.token');
        $this->travel(31)->minutes();

        ($this->login)();

        expect(PersonalAccessToken::findToken($admin))->not->toBeNull();
    });

    test('with the idle timeout off, nothing is deleted', function () {
        config(['sanctum.idle_timeout' => 0]);
        $pc = ($this->login)();
        $this->travel(1)->days();

        ($this->login)();

        expect(PersonalAccessToken::count())->toBe(2);
        ($this->call)('GET', '/api/me', $pc)->assertOk();
    });
});

describe('changing the password in Edit Profil', function () {
    test('signs out the other devices and keeps this one', function () {
        $pc = ($this->login)();
        $phone = ($this->login)();

        ($this->call)('PATCH', '/api/me/update', $phone, [
            'password' => 'sandi-baru-123',
            'password_confirmation' => 'sandi-baru-123',
        ])->assertOk();

        ($this->call)('GET', '/api/me', $pc)->assertUnauthorized();
        ($this->call)('GET', '/api/me', $phone)->assertOk();
        $this->postJson('/api/login', ['identifier' => 'budi', 'password' => 'sandi-baru-123'])->assertOk();
    });

    test('saving without a new password keeps every device and the old password', function (array $payload) {
        $pc = ($this->login)();
        $phone = ($this->login)();

        ($this->call)('PATCH', '/api/me/update', $phone, $payload)->assertOk();

        ($this->call)('GET', '/api/me', $pc)->assertOk();
        ($this->call)('GET', '/api/me', $phone)->assertOk();
        $this->postJson('/api/login', ['identifier' => 'budi', 'password' => BimbelFixture::PASSWORD])->assertOk();
    })->with([
        'no password field' => [['name' => 'Budi S.']],
        'empty password' => [['name' => 'Budi S.', 'password' => '', 'password_confirmation' => '']],
    ]);
});

describe('the admin setting a mentor\'s password in Data Mentor', function () {
    test('signs the mentor out on every device', function () {
        $pc = ($this->login)();
        $phone = ($this->login)();
        $admin = $this->postJson('/api/login', ['identifier' => 'admin', 'password' => BimbelFixture::PASSWORD])->json('data.token');

        ($this->call)('PUT', "/api/mentor/{$this->f->mBudi->id}", $admin, ['password' => 'sandi-baru-123'])->assertOk();

        ($this->call)('GET', '/api/me', $pc)->assertUnauthorized();
        ($this->call)('GET', '/api/me', $phone)->assertUnauthorized();
        ($this->call)('GET', '/api/me', $admin)->assertOk();
    });

    test('other changes keep the mentor logged in', function () {
        $pc = ($this->login)();
        $admin = $this->postJson('/api/login', ['identifier' => 'admin', 'password' => BimbelFixture::PASSWORD])->json('data.token');

        ($this->call)('PUT', "/api/mentor/{$this->f->mBudi->id}", $admin, ['alamat' => 'Jl. Dramaga 2'])->assertOk();

        ($this->call)('GET', '/api/me', $pc)->assertOk();
    });
});
