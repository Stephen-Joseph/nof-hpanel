<div class="max-w-3xl mx-auto">
    <x-layout.page-header 
        title="{{ $isEditing ? 'Edit Server Node: ' . $server?->name : 'Register Server Node' }}" 
        subtitle="Configure node connection parameters, mTLS fingerprint, and capacity."
    >
        <x-slot:actions>
            <x-ui.button href="{{ route('servers.index') }}" variant="outline" size="sm">
                <svg class="w-4 h-4 mr-1.5" fill="none" stroke="currentColor" viewBox="0 0 24 24">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M10 19l-7-7m0 0l7-7m-7 7h18" />
                </svg>
                Back to Servers
            </x-ui.button>
        </x-slot:actions>
    </x-layout.page-header>

    <form wire:submit="save" novalidate class="space-y-6">
        <x-ui.card class="space-y-4">
            <h3 class="text-base font-semibold text-main border-b border-border pb-3">Node Identity &amp; Connectivity</h3>

            <div>
                <label class="block text-xs font-medium text-muted mb-1.5">Display Name</label>
                <x-ui.input type="text" wire:model="name" required placeholder="e.g. Node 1 (Frankfurt)" />
                @error('name') <span class="text-xs text-rose-500 block mt-1">{{ $message }}</span> @enderror
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-medium text-muted mb-1.5">Hostname</label>
                    <x-ui.input type="text" wire:model="hostname" required placeholder="node1.example.com" class="font-mono" />
                    @error('hostname') <span class="text-xs text-rose-500 block mt-1">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-muted mb-1.5">Private / WireGuard IP</label>
                    <x-ui.input type="text" wire:model="private_ip" required placeholder="10.0.0.1" class="font-mono" />
                    @error('private_ip') <span class="text-xs text-rose-500 block mt-1">{{ $message }}</span> @enderror
                </div>
            </div>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-medium text-muted mb-1.5">Public IPv4 Address</label>
                    <x-ui.input type="text" wire:model="public_ip" required placeholder="e.g. 198.51.100.1" class="font-mono" />
                    <span class="text-[11px] text-muted mt-1 block">Traffic-facing public IPv4 for DNS A records.</span>
                    @error('public_ip') <span class="text-xs text-rose-500 block mt-1">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-muted mb-1.5">Public IPv6 Address (Optional)</label>
                    <x-ui.input type="text" wire:model="public_ipv6" placeholder="e.g. 2001:db8::1" class="font-mono" />
                    <span class="text-[11px] text-muted mt-1 block">Optional IPv6 for DNS AAAA records.</span>
                    @error('public_ipv6') <span class="text-xs text-rose-500 block mt-1">{{ $message }}</span> @enderror
                </div>
            </div>

            <div>
                <div class="flex items-center justify-between mb-1.5">
                    <label class="block text-xs font-medium text-muted">Node Edge Hostname</label>
                    <div class="flex items-center gap-2">
                        @if ($edgeDnsOk === true)
                            <x-ui.chip variant="success" size="xs" dot>Edge DNS OK</x-ui.chip>
                        @elseif ($edgeDnsOk === false)
                            <x-ui.chip variant="danger" size="xs" dot>Edge DNS Mismatch</x-ui.chip>
                        @endif
                        <button type="button" wire:click="checkEdgeDns" wire:loading.attr="disabled" class="text-xs text-primary-500 hover:text-primary-600 font-medium cursor-pointer">
                            <span wire:loading.remove wire:target="checkEdgeDns">Check edge DNS</span>
                            <span wire:loading wire:target="checkEdgeDns">Checking...</span>
                        </button>
                    </div>
                </div>
                <x-ui.input type="text" wire:model="edge_host" placeholder="e.g. edge-node-1.nexorafox.in" class="font-mono" />
                <span class="text-[11px] text-muted mt-1 block">Per-node edge hostname for customer CNAME pointing. Defaults to edge-&lt;slug&gt;.{{ config('hpanel.edge_base', 'nexorafox.in') }}.</span>
                @if ($edgeDnsMessage)
                    <div class="mt-2 text-xs {{ $edgeDnsOk ? 'text-emerald-500' : 'text-rose-500' }}">
                        {{ $edgeDnsMessage }}
                    </div>
                @endif
                @error('edge_host') <span class="text-xs text-rose-500 block mt-1">{{ $message }}</span> @enderror
            </div>

            <div>
                <label class="block text-xs font-medium text-muted mb-1.5">Agent URL</label>
                <x-ui.input type="url" wire:model="agent_url" required placeholder="https://10.0.0.1:8443" class="font-mono" />
                <span class="text-[11px] text-muted mt-1 block">Panel communicates with the Go agent exclusively over this mTLS HTTPS address.</span>
                @error('agent_url') <span class="text-xs text-rose-500 block mt-1">{{ $message }}</span> @enderror
            </div>

            <div>
                <div class="flex items-center justify-between gap-2 mb-1.5">
                    <label class="block text-xs font-medium text-muted">phpMyAdmin URL (Optional)</label>
                    @if ($pmaTestOk === true)
                        <x-ui.chip variant="success" size="xs" dot>SSO Endpoint OK (403)</x-ui.chip>
                    @elseif ($pmaTestOk === false)
                        <x-ui.chip variant="danger" size="xs" dot>Test Failed</x-ui.chip>
                    @endif
                </div>
                <div class="flex items-center gap-2">
                    <x-ui.input type="url" wire:model="pma_url" placeholder="https://pma.example.com" class="font-mono flex-1" />
                    <x-ui.button type="button" wire:click="testPhpMyAdmin" variant="outline" size="sm" class="shrink-0">
                        Test phpMyAdmin
                    </x-ui.button>
                </div>
                <span class="text-[11px] text-muted mt-1 block">HTTPS host-only URL for this node's isolated phpMyAdmin (no path). Testing requests <code>/signon.php</code> without a token and expects HTTP 403.</span>
                @if ($pmaTestMessage)
                    <span class="text-[11px] mt-1 block {{ $pmaTestOk ? 'text-emerald-600 dark:text-emerald-400' : 'text-rose-500' }}">{{ $pmaTestMessage }}</span>
                @endif
                @error('pma_url') <span class="text-xs text-rose-500 block mt-1">{{ $message }}</span> @enderror
            </div>

            <div>
                <label class="block text-xs font-medium text-muted mb-1.5">Agent Public Cert SHA-256 Fingerprint</label>
                <x-ui.input type="text" wire:model="agent_public_cert_fingerprint" placeholder="Optional 64-char hex SHA-256" class="font-mono" />
                @error('agent_public_cert_fingerprint') <span class="text-xs text-rose-500 block mt-1">{{ $message }}</span> @enderror
            </div>

            <div>
                <label class="block text-xs font-medium text-muted mb-1.5">Node Status</label>
                <x-ui.select wire:model="status" required>
                    @foreach ($statuses as $st)
                        <option value="{{ $st->value }}">{{ $st->label() }}</option>
                    @endforeach
                </x-ui.select>
            </div>
        </x-ui.card>

        <x-ui.card class="space-y-4">
            <h3 class="text-base font-semibold text-main border-b border-border pb-3">Node Hardware Capacity</h3>

            <div class="grid grid-cols-1 sm:grid-cols-2 gap-4">
                <div>
                    <label class="block text-xs font-medium text-muted mb-1.5">Max Hosting Accounts</label>
                    <x-ui.input type="number" wire:model="max_accounts" required min="1" max="10000" class="font-mono" />
                    @error('max_accounts') <span class="text-xs text-rose-500 block mt-1">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-muted mb-1.5">CPU Cores</label>
                    <x-ui.input type="number" wire:model="cpu_cores" min="1" max="256" placeholder="e.g. 16" class="font-mono" />
                    @error('cpu_cores') <span class="text-xs text-rose-500 block mt-1">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-muted mb-1.5">Total RAM (MB)</label>
                    <x-ui.input type="number" wire:model="memory_mb" min="512" placeholder="e.g. 32768 (32GB)" class="font-mono" />
                    @error('memory_mb') <span class="text-xs text-rose-500 block mt-1">{{ $message }}</span> @enderror
                </div>

                <div>
                    <label class="block text-xs font-medium text-muted mb-1.5">Total Storage (MB)</label>
                    <x-ui.input type="number" wire:model="storage_mb" min="1024" placeholder="e.g. 1000000 (1TB)" class="font-mono" />
                    @error('storage_mb') <span class="text-xs text-rose-500 block mt-1">{{ $message }}</span> @enderror
                </div>
            </div>
        </x-ui.card>

        <div class="flex items-center justify-end gap-3">
            <x-ui.button href="{{ route('servers.index') }}" variant="ghost" size="sm">
                Cancel
            </x-ui.button>
            <x-ui.button type="submit" variant="primary" size="sm">
                {{ $isEditing ? 'Save Changes' : 'Register Node' }}
            </x-ui.button>
        </div>
    </form>
</div>
