<?php

declare(strict_types=1);

namespace Nosun\ExceptionCenter\Transport;

use Aws\Credentials\AssumeRoleCredentialProvider;
use Aws\Credentials\CredentialProvider;
use Aws\Sqs\SqsClient;
use Aws\Sts\StsClient;
use InvalidArgumentException;

/** Builds an isolated client without mutating the process or Laravel's AWS connections. */
final class SqsClientFactory
{
    public function make(array $config, bool $consumer = false): SqsClient
    {
        return new SqsClient($this->options($config, $consumer));
    }

    public function options(array $config, bool $consumer = false): array
    {
        $region = trim((string) ($config['region'] ?? ''));
        if ($region === '') {
            throw new InvalidArgumentException('Exception SQS region is required.');
        }

        $connect = max(0.05, (int) ($config['connect_timeout_ms'] ?? 500) / 1000);
        $credentials = $config['credentials'] ?? [];
        $key = trim((string) ($credentials['key'] ?? ''));
        $secret = trim((string) ($credentials['secret'] ?? ''));
        $token = trim((string) ($credentials['token'] ?? ''));
        $profile = trim((string) ($credentials['profile'] ?? ''));
        $file = trim((string) ($credentials['file'] ?? ''));
        if (($key === '') !== ($secret === '') || ($token !== '' && $key === '')) {
            throw new InvalidArgumentException('Exception AWS credentials are incomplete.');
        }
        if ($profile !== '' && $key !== '') {
            throw new InvalidArgumentException('Choose either exception AWS profile or explicit credentials.');
        }
        if ($file !== '' && ($profile === '' || $file[0] !== '/')) {
            throw new InvalidArgumentException('An absolute exception credentials file requires a named profile.');
        }

        $provider = match (true) {
            $key !== '' => CredentialProvider::fromCredentials(new \Aws\Credentials\Credentials($key, $secret, $token ?: null)),
            default => CredentialProvider::defaultProvider(['timeout' => $connect, 'retries' => 0]),
        };
        // A named profile is authoritative: unlike defaultProvider it must not fall back to env/IMDS.
        if ($file !== '') {
            // Read only this application-specific file; never fall back to another AWS identity.
            $provider = CredentialProvider::memoize(CredentialProvider::ini($profile, $file));
        } elseif ($profile !== '') {
            $configFile = getenv('AWS_CONFIG_FILE') ?: CredentialProvider::getHomeDir() . '/.aws/config';
            $provider = CredentialProvider::memoize(CredentialProvider::chain(
                CredentialProvider::sso($profile),
                CredentialProvider::login($profile),
                CredentialProvider::process($profile),
                CredentialProvider::ini($profile),
                CredentialProvider::process('profile ' . $profile, $configFile),
                CredentialProvider::ini('profile ' . $profile, $configFile),
            ));
        }

        $timeout = $consumer
            ? max(30.0, (int) ($config['wait_seconds'] ?? 20) + 10.0)
            : max($connect, (int) ($config['send_timeout_ms'] ?? 1000) / 1000);
        $role = trim((string) ($credentials['role_arn'] ?? ''));
        if ($role !== '') {
            $parameters = ['RoleArn' => $role, 'RoleSessionName' => 'exception-center'];
            if (!empty($credentials['external_id'])) {
                $parameters['ExternalId'] = $credentials['external_id'];
            }
            $provider = CredentialProvider::memoize(new AssumeRoleCredentialProvider([
                'client' => new StsClient([
                    'version' => '2011-06-15', 'region' => $region, 'credentials' => $provider,
                    'retries' => 0, 'http' => ['connect_timeout' => $connect, 'timeout' => $timeout],
                ]),
                'assume_role_params' => $parameters,
            ]));
        } elseif (!empty($credentials['external_id'])) {
            throw new InvalidArgumentException('Exception AWS external ID requires a role ARN.');
        }

        return [
            'version' => '2012-11-05', 'region' => $region, 'credentials' => $provider,
            'retries' => 0,
            'http' => ['connect_timeout' => $connect, 'timeout' => $timeout],
        ];
    }
}
