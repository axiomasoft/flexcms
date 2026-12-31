<?php

declare(strict_types=1);

namespace Tests\Unit\Core\Runtime;

use Flex\Runtime\Data\KeyRing;
use Flex\Runtime\FileSecrets;
use Flex\Runtime\Wire\MountedWireKeys;
use PHPUnit\Framework\TestCase;

final class FileSecretsKeyRingTest extends TestCase
{
    public function test_keyring_caches_by_file_identity_refreshes_on_rotation_and_backs_mounted_wire_keys(): void
    {
        $dir = sys_get_temp_dir().'/flexcms-keyring-'.bin2hex(random_bytes(5));
        mkdir($dir, 0700, true);
        $path = $dir.'/auth.json';

        try {
            $k1 = random_bytes(32);
            $k2 = random_bytes(32);
            file_put_contents($path, json_encode([
                'active' => 'k1',
                'keys' => ['k1' => base64_encode($k1)],
            ], JSON_THROW_ON_ERROR));

            $secrets = new FileSecrets($dir);
            $ring1 = $secrets->keyring('auth.json');
            $ring1Again = $secrets->keyring('auth.json');

            self::assertInstanceOf(KeyRing::class, $ring1);
            self::assertSame($ring1, $ring1Again);
            self::assertSame('k1', $ring1->active);
            self::assertSame(['kid' => 'k1', 'key' => $k1], $secrets->key('auth.json', 32));

            $wireKeys = new MountedWireKeys($secrets);
            $vKey1 = $wireKeys->verificationKey('auth', 'k1');
            self::assertNotNull($vKey1);
            self::assertSame(hash_hmac('sha256', 'probe', $k1), $vKey1->mac('probe'));
            self::assertNull($wireKeys->verificationKey('auth', 'missing'));

            // Rotate via atomic rename to a new inode with a different active key.
            $tmp = $dir.'/auth.json.tmp';
            file_put_contents($tmp, json_encode([
                'active' => 'k2',
                'keys' => [
                    'k1' => base64_encode($k1),
                    'k2' => base64_encode($k2),
                ],
            ], JSON_THROW_ON_ERROR));
            rename($tmp, $path);

            $ring2 = $secrets->keyring('auth.json');
            self::assertNotSame($ring1, $ring2);
            self::assertSame('k2', $ring2->active);
            self::assertSame(hash_hmac('sha256', 'probe', $k2), $wireKeys->signingKey('auth')->mac('probe'));
            $vKey1Rotated = $wireKeys->verificationKey('auth', 'k1');
            self::assertNotNull($vKey1Rotated);
            self::assertSame(hash_hmac('sha256', 'probe', $k1), $vKey1Rotated->mac('probe'));
        } finally {
            @unlink($path);
            @unlink($dir.'/auth.json.tmp');
            @rmdir($dir);
        }
    }
}
