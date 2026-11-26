@php
    $logs = $entry->log ?? [];
@endphp

<div class="accordion" id="updatelogs">
    @foreach(array_reverse($logs) as $index =>$log)
        @php
            $release = data_get($log, 'response.selected_release', []);
            $status = data_get($log, 'status', 'unknown');
            $version = data_get($release, 'version', 'N/A');
            $channel = data_get($log, 'request.channel', 'stable');
            $repository = data_get($log, 'request.repository');
            $releaseUrl = data_get($release, 'provider_data.html_url');

            $statusClass = match ($status) {
                'success' => 'bg-success',
                'failed' => 'bg-danger',
                'processing' => 'bg-warning text-dark',
                default => 'bg-secondary',
            };
        @endphp

        <div class="card mb-2">
            <div class="card-header p-1 d-flex justify-content-between gap-3 align-items-baseline"
                 id="heading{{ $index }}">
                <p class="mb-0">
                                        <span @class(['rounded px-2 mr-2',
'bg-danger text-white' => $log['status'] == 'failed',
'bg-success text-white' => $log['status'] == 'success',
'bg-warning text-black' => $log['status'] == 'processing'
])>{{ ucfirst($log['status']) }}</span>
                    {{ \Carbon\CarbonImmutable::parse($log['requested_at'])->format('M d, Y h:i A') }}
                </p>
                <a href="#" class="text-decoration-none" type="button" data-toggle="collapse"
                   data-target="#collapse{{ $index }}"
                   aria-expanded="false" aria-controls="collapse{{ $index }}">
                    Details <i class="la la-chevron-down"></i>
                </a>
            </div>

            <div id="collapse{{ $index }}" class="collapse" aria-labelledby="heading{{ $index }}"
                 data-parent="#updatelogs">
                <div class="card-body p-2">
                    {{-- Release information --}}
                    @if ($status === 'success' && $release)
                        <div class="d-flex justify-content-between gap-1 align-items-center">
                            <h4 class="mb-0">
                                Version {{ $version }}
                                <sup class="bg-success-subtle text-success">
                                    {{ ucfirst($channel) }}
                                </sup>

                                @if (data_get($release, 'prerelease'))
                                    <sup class="badge bg-warning-subtle text-warning">
                                        Pre-release
                                    </sup>
                                @endif

                                @if (data_get($release, 'draft'))
                                    <sup class="badge bg-secondary">
                                        Draft
                                    </sup>
                                @endif
                            </h4>
                            <p class="mb-2">
                                Released:
                                {{ data_get($release, 'released_at')
                                    ? \Carbon\Carbon::parse(data_get($release, 'released_at'))->format('M d, Y')
                                    : 'Unknown' }}
                            </p>
                        </div>

                        @if ($releaseUrl)
                            <a href="{{ $releaseUrl }}"
                               target="_blank"
                               rel="noopener noreferrer">
                                View release
                                <i class="la la-external-link-alt"></i>
                            </a>
                        @endif

                    @elseif ($status === 'success')
                        <div class="text-muted">
                            No matching release information was found.
                        </div>
                    @endif

                    {{-- Error --}}
                    @if (data_get($log, 'error'))
                        <p class="text-danger mt-2">
                            {{ data_get($log, 'error') }}
                        </p>
                    @endif

                    {{-- Repository --}}
                    @if ($repository)
                            <p class="mt-3 mb-0 border-top">
                                Repository:
                                <a href="{{ $repository }}"
                                   target="_blank"
                                   rel="noopener noreferrer">
                                    {{ parse_url($repository, PHP_URL_HOST) }}
                                    /{{ basename(parse_url($repository, PHP_URL_PATH), '.git') }}
                                </a>
                            </p>
                    @endif
                </div>
            </div>
        </div>
    @endforeach
</div>
