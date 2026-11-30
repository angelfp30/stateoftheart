<?php

use App\Services\FileSearch\FileSearchCoordinationException;
use App\Services\Operations\SupervisedTrialRuntime as Runtime;

function nativeCredentialAcl(bool $directory = false, int $uid = 999): string
{
    $read = $directory ? 'r-x' : 'r--';

    return "user::{$read}\nuser:{$uid}:{$read}\ngroup::---\nmask::{$read}\nother::---\n";
}

test('native systemd ACL accepts a root owned mask without granting the owning group access', function (bool $directory, int $workerUid) {
    $stat = ['uid' => 0, 'gid' => 0, 'mode' => $directory ? 0040550 : 0100440];
    // Reproduce the old rejection of a valid native mask, for file and directory.
    expect($stat['mode'] & 0077)->not->toBe(0);
    Runtime::assertCredentialAcl($stat, nativeCredentialAcl($directory, $workerUid), $workerUid, $directory);
    expect(true)->toBeTrue();
})->with([[false, 999], [true, 999], [false, 1002], [true, 1002]]);

test('credential ACL rejects unsafe missing ambiguous or unsupported access', function (string $fault, bool $directory) {
    $stat = ['uid' => 0, 'gid' => 0, 'mode' => $directory ? 0040550 : 0100440];
    $acl = nativeCredentialAcl($directory);
    $read = $directory ? 'r-x' : 'r--';
    $workerUid = 999;
    match ($fault) {
        'group access' => $acl = str_replace('group::---', 'group::'.$read, $acl),
        'runtime group' => $acl .= "group:988:{$read}\n",
        'FPM user' => $acl .= "user:33:{$read}\n",
        'masked foreign user' => $acl .= "user:33:---\n",
        'other access' => $acl = str_replace('other::---', 'other::'.$read, $acl),
        'wrong user' => $acl = nativeCredentialAcl($directory, 1002),
        'write permission' => $acl = str_replace("user:999:{$read}", 'user:999:rw-', $acl),
        'execute permission' => $acl = str_replace("user:999:{$read}", 'user:999:--x', $acl),
        'mask write' => $acl = str_replace('mask::'.$read, 'mask::rw-', $acl),
        'mask missing' => $acl = str_replace("mask::{$read}\n", '', $acl),
        'worker missing' => $acl = str_replace("user:999:{$read}\n", '', $acl),
        'duplicate' => $acl .= "group::---\n",
        'default ACL' => $acl .= "default:user::r-x\n",
        'names instead of IDs' => $acl = str_replace('user:999:', 'user:stateoftheart-worker:', $acl),
        'malformed' => $acl = 'getfacl failed',
        'empty' => $acl = '',
        'oversized' => $acl = str_repeat($acl, 200),
        'owner worker' => $stat['uid'] = 999,
        'group runtime' => $stat['gid'] = 988,
        'other mode' => $stat['mode'] |= 0004,
        'special bits' => $stat['mode'] |= 02000,
        'wrong type' => $stat['mode'] ^= 0140000,
        'no ACL 0440' => $acl = "user::{$read}\ngroup::{$read}\nother::---\n",
        'ownership fallback' => [$stat, $acl] = [['uid' => 999, 'gid' => 988, 'mode' => $directory ? 0040500 : 0100400], "user::{$read}\ngroup::---\nother::---\n"],
        'root worker' => $workerUid = 0,
    };
    expect(fn () => Runtime::assertCredentialAcl($stat, $acl, $workerUid, $directory))
        ->toThrow(FileSearchCoordinationException::class, 'trial_credentials_acl');
})->with(['group access', 'runtime group', 'FPM user', 'masked foreign user', 'other access', 'wrong user',
    'write permission', 'execute permission', 'mask write', 'mask missing', 'worker missing', 'duplicate',
    'default ACL', 'names instead of IDs', 'malformed', 'empty', 'oversized', 'owner worker', 'group runtime',
    'other mode', 'special bits', 'wrong type', 'no ACL 0440', 'ownership fallback', 'root worker'])->with([false, true]);
