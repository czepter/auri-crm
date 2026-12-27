<?php

namespace App\Support;

use Aws\S3\S3Client;
use Illuminate\Filesystem\AwsS3V3Adapter;
use League\Flysystem\FilesystemAdapter as FlysystemAdapter;
use League\Flysystem\FilesystemOperator;

/**
 * AwsS3V3Adapter::temporaryUrl() signs against `endpoint` and swaps the base
 * URL to `temporary_url` afterwards, which breaks SigV4 because `host` is part
 * of the signature. A second client pointed at the public endpoint signs the
 * host the browser actually calls while internal traffic stays on `endpoint`.
 */
class PublicSigningS3Adapter extends AwsS3V3Adapter
{
    public function __construct(
        FilesystemOperator $driver,
        FlysystemAdapter $adapter,
        array $config,
        S3Client $client,
        private readonly S3Client $signingClient,
    ) {
        parent::__construct($driver, $adapter, $config, $client);
    }

    public function temporaryUrl($path, $expiration, array $options = [])
    {
        $command = $this->signingClient->getCommand('GetObject', array_merge([
            'Bucket' => $this->config['bucket'],
            'Key' => $this->prefixer->prefixPath($path),
        ], $options));

        return (string) $this->signingClient
            ->createPresignedRequest($command, $expiration, $options)
            ->getUri();
    }

    public function temporaryUploadUrl($path, $expiration, array $options = [])
    {
        $command = $this->signingClient->getCommand('PutObject', array_merge([
            'Bucket' => $this->config['bucket'],
            'Key' => $this->prefixer->prefixPath($path),
        ], $options));

        $signedRequest = $this->signingClient->createPresignedRequest(
            $command, $expiration, $options
        );

        return [
            'url' => (string) $signedRequest->getUri(),
            'headers' => $signedRequest->getHeaders(),
        ];
    }
}
