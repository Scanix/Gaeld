<?php

namespace Tests\Unit\Proof;

use App\Domains\Accounting\Proof\Contracts\ProtectedArchiveStorage;
use App\Domains\Accounting\Proof\S3ComplianceStorage;
use App\Domains\Accounting\Services\ArchivePackageService;
use Aws\CommandInterface;
use Aws\Exception\AwsException;
use Aws\MockHandler;
use Aws\Result;
use Aws\S3\S3Client;
use GuzzleHttp\Psr7\Response;
use GuzzleHttp\Psr7\Utils;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\File;
use PHPUnit\Framework\Attributes\DataProvider;
use Psr\Http\Message\RequestInterface;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tests\Support\ArchiveProofFixtures;
use Tests\TestCase;

class S3ComplianceStorageTest extends TestCase
{
    use ArchiveProofFixtures;

    private string $directory;

    private array $objects = [];

    private array $calls = [];

    private array $encryptionHeaders = [];

    private ?string $uncertainPutKeyFragment = null;

    private string $mode = 'COMPLIANCE';

    protected function setUp(): void
    {
        parent::setUp();
        $this->directory = sys_get_temp_dir().'/gaeld-s3-proof-'.bin2hex(random_bytes(12));
        $this->fixtureManifest($this->directory.'/package');
        config([
            'archiving.s3.bucket' => 'preservation-test',
            'archiving.s3.prefix' => 'archive',
            'archiving.s3.sse_c_enabled' => false,
            'archiving.s3.sse_c_key_file' => null,
        ]);
    }

    protected function tearDown(): void
    {
        File::deleteDirectory($this->directory);
        parent::tearDown();
    }

    public function test_storage_commands_disable_http_redirects(): void
    {
        config(['archiving.s3.endpoint' => 'https://storage.example.test']);
        // Inspect the real SDK command options without sending archive data.
        $client = (new \ReflectionMethod(S3ComplianceStorage::class, 'client'))->invoke(new S3ComplianceStorage);
        foreach (['GetObject', 'PutObject', 'PutObjectRetention'] as $operation) {
            $options = $client->getCommand($operation)['@http'];
            $this->assertFalse($options['allow_redirects'] ?? null, $operation);
        }
    }

    public function test_deposit_retains_versions_checks_bytes_and_publishes_independent_catalog(): void
    {
        $storage = $this->storage();
        $receipt = $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        $this->assertCount(2, $receipt['objects']);
        $this->assertNotEmpty($receipt['catalog']['version_id']);
        $storage->verify($this->directory.'/package', $receipt);
        $inventory = $storage->inventory('organization-one');
        $this->assertSame($receipt['manifest_sha256'], $inventory[0]['manifest_sha256']);
        $this->assertSame('package-one', $inventory[0]['package_id']);
        $this->assertSame($inventory, $storage->inventory());
        $this->assertSame(3, count(array_filter($this->calls, fn (string $call): bool => $call === 'PutObject')));
        $again = $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        $this->assertSame($receipt, $again);
        $this->assertSame(3, count(array_filter($this->calls, fn (string $call): bool => $call === 'PutObject')));
        foreach ($this->encryptionHeaders as $request) {
            $this->assertSame(['algorithm' => '', 'key' => '', 'key_md5' => ''], $request['headers']);
        }
    }

    public function test_sse_c_is_used_for_content_catalog_reconciliation_and_reads(): void
    {
        $key = $this->enableSseC();
        $this->uncertainPutKeyFragment = '/catalog/';
        $storage = $this->storage();
        $receipt = $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        $this->assertSame($receipt, $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z'));
        $this->assertCount(3, $this->objects);
        $this->assertSame(3, count(array_filter($this->calls, fn (string $call): bool => $call === 'PutObject')));
        $this->assertSame($receipt, $storage->inventory('organization-one')[0]);
        $protected = $storage->protect($receipt, '2040-01-01T00:00:00Z', true);
        $storage->verify($this->directory.'/package', $protected);

        foreach ($this->encryptionHeaders as $request) {
            $expected = in_array($request['operation'], ['HeadObject', 'PutObject', 'GetObject'], true)
                ? ['algorithm' => 'AES256', 'key' => base64_encode($key), 'key_md5' => base64_encode(md5($key, true))]
                : ['algorithm' => '', 'key' => '', 'key_md5' => ''];
            $this->assertSame($expected, $request['headers'], $request['operation']);
        }
        $this->assertStringNotContainsString(base64_encode($key), json_encode($protected, JSON_THROW_ON_ERROR));
    }

    #[DataProvider('invalidSseCConfigurations')]
    public function test_sse_c_configuration_is_rejected_before_storage_is_accessed(?string $endpoint, ?string $material): void
    {
        $path = $this->directory.'/archive-key';
        if ($material !== null) {
            file_put_contents($path, $material);
        }
        config([
            'archiving.s3.endpoint' => $endpoint,
            'archiving.s3.sse_c_enabled' => true,
            'archiving.s3.sse_c_key_file' => $path,
        ]);
        $this->expectException(RuntimeException::class);
        try {
            $this->storage()->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        } finally {
            $this->assertSame([], $this->calls);
        }
    }

    public static function invalidSseCConfigurations(): array
    {
        $material = base64_encode(str_repeat('k', 32));

        return [
            'missing key file' => ['https://storage.example.test', null],
            'invalid base64' => ['https://storage.example.test', '<invalid>'],
            'noncanonical base64' => ['https://storage.example.test', rtrim($material, '=')],
            'wrong key size' => ['https://storage.example.test', base64_encode(str_repeat('k', 31))],
            'missing explicit endpoint' => [null, $material],
            'cleartext endpoint' => ['http://storage.example.test', $material],
        ];
    }

    #[DataProvider('invalidSseCReadbacks')]
    public function test_sse_c_readback_rejects_invalid_provider_responses(string $target, string $field, ?string $value): void
    {
        $this->enableSseC();
        $storage = $this->storage();
        $receipt = $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        $object = $target === 'catalog' ? $receipt['catalog'] : $receipt['objects'][0];
        $this->objects[$object['key']]['get_response_override'] = [$field => $value];
        $this->expectException(RuntimeException::class);
        if ($target === 'catalog') {
            $storage->inventory('organization-one');
        } else {
            $storage->verify($this->directory.'/package', $receipt);
        }
    }

    public static function invalidSseCReadbacks(): array
    {
        return [
            'missing encryption on content' => ['content', 'SSECustomerAlgorithm', null],
            'missing encryption on catalog' => ['catalog', 'SSECustomerAlgorithm', null],
            'wrong content version' => ['content', 'VersionId', 'another-version'],
            'wrong catalog version' => ['catalog', 'VersionId', 'another-version'],
            'wrong echoed key digest' => ['content', 'SSECustomerKeyMD5', base64_encode(md5('different-key', true))],
            'changed encrypted content' => ['content', 'Body', 'tampered'],
        ];
    }

    public function test_sse_c_wrong_key_failure_does_not_retry_in_plaintext_or_disclose_provider_details(): void
    {
        $this->enableSseC();
        $receipt = $this->storage()->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        $wrong = $this->enableSseC('x');
        $this->encryptionHeaders = [];
        try {
            $this->storage()->verify($this->directory.'/package', $receipt);
            $this->fail('An encrypted version was readable with a different configured key.');
        } catch (RuntimeException $exception) {
            $this->assertNotInstanceOf(AwsException::class, $exception);
            $this->assertNull($exception->getPrevious());
            $this->assertStringNotContainsString('private provider detail', $exception->getMessage());
            $this->assertStringNotContainsString(base64_encode($wrong), $exception->getMessage());
        }
        $reads = array_values(array_filter($this->encryptionHeaders, fn (array $request): bool => $request['operation'] === 'GetObject'));
        $this->assertCount(1, $reads);
        $this->assertSame(base64_encode($wrong), $reads[0]['headers']['key']);
    }

    public function test_database_key_reordering_preserves_the_original_immutable_catalog_binding(): void
    {
        $storage = $this->storage();
        $receipt = $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        // A jsonb round trip may reorder JSON object keys, including those nested inside lists.
        $persisted = json_decode(ArchivePackageService::json($receipt), true, 512, JSON_THROW_ON_ERROR);
        $this->assertNotSame($receipt, $persisted);
        $storage->verify($this->directory.'/package', $persisted);

        $persisted['schema_version'] = '1.0.1';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('catalog does not match');
        $storage->verify($this->directory.'/package', $persisted);
    }

    public function test_uncertain_successful_put_is_reconciled_without_a_second_version(): void
    {
        $this->uncertainPutKeyFragment = '/package-one/';
        $receipt = $this->storage()->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        $this->assertCount(2, $receipt['objects']);
        $this->assertCount(3, $this->objects);
        $this->assertSame(3, count(array_filter($this->calls, fn (string $call): bool => $call === 'PutObject')));
    }

    public function test_governance_mode_cannot_be_reported_as_compliance(): void
    {
        $this->mode = 'GOVERNANCE';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('not protected');
        $this->storage()->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
    }

    public function test_shortened_remote_retention_is_rejected(): void
    {
        $storage = $this->storage();
        $receipt = $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        $first = array_key_first($this->objects);
        $this->objects[$first]['retention'] = new \DateTimeImmutable('2030-01-01');
        $this->expectException(RuntimeException::class);
        $storage->verify($this->directory.'/package', $receipt);
    }

    public function test_changed_remote_content_is_detected_even_with_original_metadata(): void
    {
        $storage = $this->storage();
        $receipt = $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        $first = array_key_first($this->objects);
        $this->objects[$first]['body'] = 'tampered';
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('Read-back');
        $storage->verify($this->directory.'/package', $receipt);
    }

    public function test_incomplete_receipt_is_rejected(): void
    {
        $storage = $this->storage();
        $receipt = $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        array_pop($receipt['objects']);
        $this->expectException(RuntimeException::class);
        $storage->verify($this->directory.'/package', $receipt);
    }

    public function test_retention_extension_and_legal_hold_are_verified_and_catalogued(): void
    {
        $storage = $this->storage();
        $receipt = $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        $protected = $storage->protect($receipt, '2040-01-01T00:00:00Z', true);
        $this->assertTrue($protected['legal_hold']);
        $this->assertNotSame($receipt['catalog']['key'], $protected['catalog']['key']);
        $storage->verify($this->directory.'/package', $protected);
        $this->expectException(RuntimeException::class);
        $storage->protect($protected, '2039-01-01T00:00:00Z', true);
    }

    public function test_legal_hold_protects_all_historical_catalogs_after_evidence_is_added(): void
    {
        $storage = $this->storage();
        $original = $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        mkdir($this->directory.'/package/evidence');
        file_put_contents($this->directory.'/package/evidence/renewal-proof.bin', 'additional retained evidence');
        $renewed = $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        $this->assertNotSame($original['catalog']['key'], $renewed['catalog']['key']);
        $protected = $storage->protect($renewed, '2040-01-01T00:00:00Z', true);
        foreach ([$original, $renewed, $protected] as $receipt) {
            $this->assertSame('ON', $this->objects[$receipt['catalog']['key']]['hold']);
            $this->assertSame('2040-01-01', $this->objects[$receipt['catalog']['key']]['retention']->format('Y-m-d'));
        }
        $storage->verify($this->directory.'/package', $protected);
    }

    public function test_restoring_an_old_package_and_its_old_receipt_cannot_hide_a_retained_renewal(): void
    {
        $storage = $this->storage();
        $original = $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        File::copyDirectory($this->directory.'/package', $this->directory.'/older-copy');
        mkdir($this->directory.'/package/evidence');
        file_put_contents($this->directory.'/package/evidence/renewal-proof.bin', 'additional retained evidence');
        $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('omits evidence already recorded');
        $storage->verify($this->directory.'/older-copy', $original);
    }

    public function test_offline_checkpoint_detects_a_missing_tenant_and_an_older_renewal(): void
    {
        $storage = $this->storage();
        $this->app->instance(ProtectedArchiveStorage::class, $storage);
        $this->assertSame(1, Artisan::call('archive:inventory'));
        $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        mkdir($this->directory.'/package/evidence');
        file_put_contents($this->directory.'/package/evidence/renewal.bin', 'new renewal');
        $renewed = $storage->deposit($this->directory.'/package', '2038-01-01T00:00:00Z');
        $second = $this->fixtureManifest($this->directory.'/second');
        $second['organization_id'] = 'organization-two';
        file_put_contents($this->directory.'/second/manifest.json', json_encode($second, JSON_THROW_ON_ERROR));
        $other = $storage->deposit($this->directory.'/second', '2038-01-01T00:00:00Z');
        $this->assertSame(0, Artisan::call('archive:inventory'));
        $checkpoint = Artisan::output();
        $snapshot = $this->directory.'/checkpoint.json';
        file_put_contents($snapshot, $checkpoint);
        $root = $this->directory.'/recovery';
        foreach ($this->objects as $key => $object) {
            File::ensureDirectoryExists(dirname($root.'/'.$key));
            file_put_contents($root.'/'.$key, $object['body']);
        }
        $verify = new Process([PHP_BINARY, base_path('scripts/archive-verifier/verify-inventory.php'),
            '--directory='.$root, '--checkpoint='.$snapshot, '--expected-checkpoint-sha256='.hash('sha256', $checkpoint)]);
        $verify->mustRun();
        $result = json_decode($verify->getOutput(), true, 512, JSON_THROW_ON_ERROR);
        $this->assertSame(2, $result['organizations']);
        $this->assertSame(3, $result['catalog_versions']);
        $this->assertFalse($result['live_storage_protection_checked']);

        $renewalFile = $root.'/'.$renewed['catalog']['key'];
        unlink($renewalFile);
        $this->assertSame(1, $verify->run());
        file_put_contents($renewalFile, $this->objects[$renewed['catalog']['key']]['body']);
        $renewalObject = collect($renewed['objects'])->firstWhere('path', 'evidence/renewal.bin');
        file_put_contents($root.'/'.$renewalObject['key'], 'old renewal');
        $this->assertSame(1, $verify->run());
        file_put_contents($root.'/'.$renewalObject['key'], 'new renewal');
        File::deleteDirectory($root.'/archive/organization-two');
        $this->assertSame(1, $verify->run());
        unlink($root.'/'.$other['catalog']['key']);
        file_put_contents($snapshot, $checkpoint.' ');
        $this->assertSame(1, $verify->run());
        $this->assertStringContainsString('independently retained digest', $verify->getErrorOutput());
    }

    private function enableSseC(string $character = 'k'): string
    {
        $key = str_repeat($character, 32);
        $path = $this->directory.'/archive-key';
        file_put_contents($path, base64_encode($key)."\n");
        chmod($path, 0600);
        config([
            'archiving.s3.endpoint' => 'https://storage.example.test',
            'archiving.s3.sse_c_enabled' => true,
            'archiving.s3.sse_c_key_file' => $path,
        ]);

        return $key;
    }

    private function storage(): S3ComplianceStorage
    {
        $mock = new MockHandler;
        for ($index = 0; $index < 200; $index++) {
            $mock->append(function (CommandInterface $command, RequestInterface $request) {
                $name = $command->getName();
                $this->calls[] = $name;
                $headers = [
                    'algorithm' => $request->getHeaderLine('x-amz-server-side-encryption-customer-algorithm'),
                    'key' => $request->getHeaderLine('x-amz-server-side-encryption-customer-key'),
                    'key_md5' => $request->getHeaderLine('x-amz-server-side-encryption-customer-key-md5'),
                ];
                $this->encryptionHeaders[] = ['operation' => $name, 'headers' => $headers];
                $key = $command['Key'];
                if ($name === 'GetBucketVersioning') {
                    return new Result(['Status' => 'Enabled']);
                }
                if ($name === 'GetObjectLockConfiguration') {
                    return new Result(['ObjectLockConfiguration' => ['ObjectLockEnabled' => 'Enabled']]);
                }
                if ($name === 'ListObjectVersions') {
                    $versions = [];
                    foreach ($this->objects as $objectKey => $object) {
                        if (str_starts_with($objectKey, $command['Prefix'])) {
                            $versions[] = ['Key' => $objectKey, 'VersionId' => $object['version']];
                        }
                    }

                    return new Result(['Versions' => $versions, 'IsTruncated' => false]);
                }
                if ($name === 'PutObject') {
                    $this->assertSame('*', $command['IfNoneMatch']);
                    $this->assertSame('COMPLIANCE', $command['ObjectLockMode']);
                    $body = is_resource($command['Body']) ? stream_get_contents($command['Body']) : (string) $command['Body'];
                    $this->objects[$key] = [
                        'body' => $body,
                        'version' => 'version-'.count($this->objects),
                        'retention' => $command['ObjectLockRetainUntilDate'],
                        'hold' => 'OFF',
                        'encryption' => $headers['algorithm'] === '' ? [] : [
                            'SSECustomerAlgorithm' => $headers['algorithm'],
                            'SSECustomerKeyMD5' => $headers['key_md5'],
                        ],
                    ];
                    if ($this->uncertainPutKeyFragment !== null && str_contains($key, $this->uncertainPutKeyFragment)) {
                        $this->uncertainPutKeyFragment = null;

                        return new AwsException('Connection lost after upload', $command, ['connection_error' => true]);
                    }

                    return new Result(['VersionId' => $this->objects[$key]['version']]);
                }
                if (! isset($this->objects[$key])) {
                    return new AwsException('Not found', $command, ['response' => new Response(404)]);
                }
                $object = $this->objects[$key];
                if (in_array($name, ['HeadObject', 'GetObject'], true) && ($object['encryption']['SSECustomerKeyMD5'] ?? '') !== $headers['key_md5']) {
                    return new AwsException('private provider detail '.$headers['key'], $command, [
                        'request' => $request,
                        'response' => new Response(400, [], 'private provider detail'),
                        'code' => 'InvalidArgument',
                    ]);
                }
                if ($name === 'HeadObject') {
                    return new Result(['VersionId' => $object['version']] + $object['encryption']);
                }
                $this->assertSame($object['version'], $command['VersionId']);
                if ($name === 'GetObjectRetention') {
                    return new Result(['Retention' => ['Mode' => $this->mode, 'RetainUntilDate' => $object['retention']]]);
                }
                if ($name === 'PutObjectRetention') {
                    $this->objects[$key]['retention'] = $command['Retention']['RetainUntilDate'];

                    return new Result;
                }
                if ($name === 'PutObjectLegalHold') {
                    $this->objects[$key]['hold'] = $command['LegalHold']['Status'];

                    return new Result;
                }
                if ($name === 'GetObjectLegalHold') {
                    return new Result(['LegalHold' => ['Status' => $object['hold']]]);
                }
                if ($name === 'GetObject') {
                    $response = ['Body' => $object['body'], 'VersionId' => $object['version']] + $object['encryption'];
                    $response = array_replace($response, $object['get_response_override'] ?? []);
                    $response['Body'] = Utils::streamFor($response['Body']);

                    return new Result($response);
                }
                throw new RuntimeException('Unexpected S3 command: '.$name);
            });
        }

        return new S3ComplianceStorage(new S3Client(['region' => 'eu-central-1', 'version' => '2006-03-01', 'credentials' => ['key' => 'fixture', 'secret' => 'fixture'], 'handler' => $mock, 'retries' => 0]));
    }
}
