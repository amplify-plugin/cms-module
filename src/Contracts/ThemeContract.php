<?php

namespace Amplify\System\Cms\Contracts;

use Illuminate\Http\Client\PendingRequest;

interface ThemeContract
{
    public function getVersions(array $source, array $credentials = []): array;

    public function getRelease(
        array $source,
        string $version,
        array $credentials = []
    ): array;

    public function getDownloads(
        array $source,
        string $version,
        array $credentials = []
    ): PendingRequest;
}
