<?php
declare(strict_types=1);

use FileMagician\Modules\Server\Services\UpdateKeys;
use PHPUnit\Framework\TestCase;

final class UpdateKeysTest extends TestCase
{
    private string $recovery;
    private array $installed;

    protected function setUp(): void
    {
        $this->recovery = sodium_crypto_sign_keypair();
        $this->installed = $this->certificate(2);
    }

    private function certificate(int $generation, ?string $release = null): array
    {
        $release ??= base64_encode(sodium_crypto_sign_publickey(sodium_crypto_sign_keypair()));
        $recovery = base64_encode(sodium_crypto_sign_publickey($this->recovery));
        $authorization = base64_encode(sodium_crypto_sign_detached(
            "fileMagician release key v1\n$generation\n$release\n", sodium_crypto_sign_secretkey($this->recovery)
        ));
        return compact('recovery', 'release', 'generation', 'authorization');
    }

    public function testDirectUpgradeMaySkipGenerations(): void
    {
        UpdateKeys::validate($this->installed, $this->installed);
        UpdateKeys::validate($this->certificate(5), $this->installed);
        $this->addToAssertionCount(2);
    }

    public function testRejectsRollbackSubstitutionAndMalformedAuthorizations(): void
    {
        $next = $this->certificate(3);
        $cases = [
            'rollback'=>$this->certificate(1),
            'conflicting generation'=>$this->certificate(2),
            'unchanged key'=>$this->certificate(3, $this->installed['release']),
            'shared key'=>$this->certificate(3, $this->installed['recovery']),
            'modified generation'=>['generation'=>4] + $next,
            'modified key'=>['release'=>$this->certificate(3)['release']] + $next,
            'string generation'=>['generation'=>'3'] + $next,
            'malformed key'=>['release'=>'!'] + $next,
            'malformed proof'=>['authorization'=>$next['authorization']."\n"] + $next,
            'missing proof'=>array_diff_key($next, ['authorization'=>true]),
        ];
        $this->recovery = sodium_crypto_sign_keypair();
        $cases['different root'] = $this->certificate(3);
        foreach ($cases as $name=>$candidate) {
            try {
                UpdateKeys::validate($candidate, $this->installed);
                self::fail("Accepted $name");
            } catch (RuntimeException $error) {
                self::assertSame(409, $error->getCode(), $name);
            }
        }
    }
}
