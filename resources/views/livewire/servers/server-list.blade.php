<div>
    <x-layout.page-header 
        title="Server Nodes" 
        subtitle="Linux servers running the Go agent daemon over private WireGuard networks."
    >
        <x-slot:actions>
            <div class="flex items-center gap-2">
                <x-ui.button type="button" wire:click="openEnrollModal" variant="outline" size="sm">
                    ⚡ Enroll Node via Token
                </x-ui.button>
                <x-ui.button href="{{ route('servers.create') }}" variant="primary" size="sm">
                    + Manual Add Node
                </x-ui.button>
            </div>
        </x-slot:actions>
    </x-layout.page-header>

    @if (! empty($edgeWarning))
        <div class="mb-6 p-4 rounded-2xl bg-amber-500/10 border border-amber-500/20 text-xs text-amber-600 dark:text-amber-400 flex items-start gap-3">
            <svg class="w-5 h-5 shrink-0 text-amber-500 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
            </svg>
            <div>
                <span class="font-bold">Edge Routing Warning:</span> {{ $edgeWarning }}
            </div>
        </div>
    @endif

    @foreach ($servers as $srv)
        @if ($srv->accounts_count > 0 && $srv->edge_dns_checked_at && ! $srv->edge_dns_ok)
            <div class="mb-4 p-4 rounded-2xl bg-amber-500/10 border border-amber-500/20 text-xs text-amber-700 dark:text-amber-300 flex items-start gap-3">
                <svg class="w-5 h-5 shrink-0 text-amber-500 mt-0.5" fill="none" viewBox="0 0 24 24" stroke="currentColor">
                    <path stroke-linecap="round" stroke-linejoin="round" stroke-width="2" d="M12 9v2m0 4h.01m-6.938 4h13.856c1.54 0 2.502-1.667 1.732-3L13.732 4c-.77-1.333-2.694-1.333-3.464 0L3.34 16c-.77 1.333.192 3 1.732 3z" />
                </svg>
                <div>
                    <span class="font-bold">Edge DNS Warning for {{ $srv->name }}:</span> Node hosts {{ $srv->accounts_count }} account(s), but its edge host (<code>{{ $srv->edge_host }}</code>) does not resolve to its public IP (<code>{{ $srv->public_ip }}</code>). Domains assigned to this node will fail DNS routing.
                </div>
            </div>
        @endif
    @endforeach

    <x-ui.card class="p-0 overflow-hidden">
        <div class="overflow-x-auto">
            <table class="w-full text-left border-collapse text-xs">
                <thead>
                    <tr class="border-b border-border bg-shell/50 text-muted font-medium">
                        <th class="py-3 px-6">Server Name &amp; Hostname</th>
                        <th class="py-3 px-6">Private IP / Agent URL</th>
                        <th class="py-3 px-6">Hardware Spec</th>
                        <th class="py-3 px-6">Capacity &amp; Load</th>
                        <th class="py-3 px-6">Status</th>
                        <th class="py-3 px-6 text-right">Actions</th>
                    </tr>
                </thead>
                <tbody class="divide-y divide-border text-main">
                    @forelse ($servers as $srv)
                        <tr class="hover:bg-shell/40 transition">
                            <td class="px-6 py-4 whitespace-nowrap">
                                <div class="flex items-center gap-2">
                                    <span class="font-semibold text-main">{{ $srv->name }}</span>
                                    @if ($srv->edge_dns_checked_at)
                                        @if ($srv->edge_dns_ok)
                                            <x-ui.chip variant="success" size="xs" dot>Edge DNS OK</x-ui.chip>
                                        @else
                                            <x-ui.chip variant="danger" size="xs" dot>Edge DNS Mismatch</x-ui.chip>
                                        @endif
                                    @else
                                        <x-ui.chip variant="neutral" size="xs">DNS Unchecked</x-ui.chip>
                                    @endif
                                </div>
                                <span class="block text-xs font-mono text-muted">{{ $srv->hostname }}</span>
                                @if ($srv->edge_host)
                                    <span class="block text-[11px] font-mono text-primary-500">{{ $srv->edge_host }} &middot; {{ $srv->public_ip }}</span>
                                @endif
                                @if ($srv->pma_url)
                                    <span class="block text-[11px] font-mono text-muted">PMA: {{ $srv->pma_url }}</span>
                                @else
                                    <span class="block text-[11px] text-amber-600 dark:text-amber-400">PMA: Not configured</span>
                                @endif
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-xs font-mono">
                                <span class="text-main font-medium">{{ $srv->private_ip }}</span>
                                <span class="block text-muted text-[11px]">{{ $srv->agent_url }}</span>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-xs text-muted">
                                {{ $srv->cpu_cores ?? '?' }} Cores &middot;
                                {{ round(($srv->memory_mb ?? 0) / 1024, 1) }} GB RAM &middot;
                                {{ round(($srv->storage_mb ?? 0) / 1024, 1) }} GB Disk
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-xs font-mono">
                                <span class="text-main font-semibold">{{ $srv->accounts_count }}</span> / {{ $srv->max_accounts }} accounts
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap">
                                <x-ui.chip :variant="match($srv->status) {
                                    App\Enums\ServerStatus::ACTIVE => 'success',
                                    App\Enums\ServerStatus::DRAINING => 'info',
                                    App\Enums\ServerStatus::MAINTENANCE => 'warning',
                                    default => 'danger',
                                }" size="sm">
                                    {{ $srv->status->label() }}
                                </x-ui.chip>
                            </td>
                            <td class="px-6 py-4 whitespace-nowrap text-right text-xs">
                                <div class="flex items-center justify-end gap-3">
                                    <button type="button" wire:click="checkNodeEdgeDns({{ $srv->id }})"
                                        class="text-xs font-medium cursor-pointer text-primary-500 hover:text-primary-600">
                                        Check DNS
                                    </button>

                                    <button type="button" wire:click="toggleDrain({{ $srv->id }})"
                                        class="text-xs font-medium cursor-pointer {{ $srv->status === App\Enums\ServerStatus::ACTIVE ? 'text-amber-500 hover:text-amber-600' : 'text-emerald-500 hover:text-emerald-600' }}">
                                        {{ $srv->status === App\Enums\ServerStatus::ACTIVE ? 'Drain' : 'Undrain' }}
                                    </button>

                                    <button type="button" wire:click="openSftpDiagnosticModal({{ $srv->id }})"
                                        class="text-sky-500 hover:text-sky-600 font-medium cursor-pointer">
                                        SFTP Test
                                    </button>

                                    <a href="{{ route('servers.edit', $srv) }}" class="text-primary-500 hover:text-primary-600 font-medium">
                                        Edit
                                    </a>

                                    @if ($srv->accounts_count === 0)
                                        <button type="button" wire:click="deleteServer({{ $srv->id }})" wire:confirm="Are you sure you want to remove this server node?"
                                            class="text-rose-500 hover:text-rose-600 font-medium cursor-pointer">
                                            Delete
                                        </button>
                                    @endif
                                </div>
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="6" class="px-6 py-8 text-center text-muted text-xs">
                                No server nodes registered.
                            </td>
                        </tr>
                    @endforelse
                </tbody>
            </table>
        </div>
    </x-ui.card>

    <!-- Node Enrollment Modal -->
    @if ($showEnrollModal)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-950/60 backdrop-blur-xs flex items-center justify-center p-4">
            <div class="bg-card border border-border rounded-[24px] max-w-lg w-full p-6 shadow-2xl" @if($generatedToken) wire:poll.3s @endif>
                <h3 class="text-lg font-bold text-main mb-1">Enroll Server Node</h3>
                <p class="text-xs text-muted mb-4">Generate a 60-minute one-time enrollment token to automatically configure the Go agent on a target Ubuntu/Debian server.</p>

                @if ($generatedToken)
                    <div class="space-y-4" x-data="{
                        copied: false,
                        expiresAt: new Date('{{ $tokenExpiresAt }}').getTime(),
                        remaining: '',
                        updateCountdown() {
                            const now = new Date().getTime();
                            const diff = Math.max(0, Math.floor((this.expiresAt - now) / 1000));
                            const m = Math.floor(diff / 60);
                            const s = diff % 60;
                            this.remaining = `${m}m ${s < 10 ? '0' : ''}${s}s`;
                        }
                    }" x-init="updateCountdown(); setInterval(() => updateCountdown(), 1000)">
                        <div class="p-3.5 bg-emerald-500/10 border border-emerald-500/20 rounded-[14px] text-xs text-emerald-600 dark:text-emerald-400">
                            Token generated successfully! Run the command below on your remote server terminal as root.
                        </div>

                        <!-- Status & Expiry Badge row -->
                        <div class="flex items-center justify-between p-3 rounded-[14px] bg-shell border border-border text-xs">
                            <div class="flex items-center gap-2">
                                <span class="text-muted font-medium">Node Status:</span>
                                @if ($enrollmentState === 'Active')
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold bg-emerald-500/10 text-emerald-600 dark:text-emerald-400 border border-emerald-500/30">
                                        ● Active
                                    </span>
                                @elseif ($enrollmentState === 'Enrolled')
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold bg-sky-500/10 text-sky-600 dark:text-sky-400 border border-sky-500/30">
                                        ● Enrolled (Verifying health...)
                                    </span>
                                @else
                                    <span class="inline-flex items-center px-2 py-0.5 rounded-full text-[11px] font-semibold bg-amber-500/10 text-amber-600 dark:text-amber-400 border border-amber-500/30">
                                        ● Waiting for node...
                                    </span>
                                @endif
                            </div>
                            <div class="text-[11px] text-muted">
                                Expires in: <span class="font-mono font-semibold text-main" x-text="remaining"></span>
                            </div>
                        </div>

                        <div>
                            <div class="flex items-center justify-between mb-1.5">
                                <label class="block text-xs font-medium text-muted">One-Line Automated Setup Command</label>
                                <button
                                    type="button"
                                    class="text-xs text-primary-500 hover:text-primary-600 font-medium inline-flex items-center gap-1"
                                    x-on:click="navigator.clipboard.writeText($refs.cmdText.value); copied = true; setTimeout(() => copied = false, 2500)"
                                >
                                    <span x-show="!copied">Copy command</span>
                                    <span x-show="copied" class="text-emerald-500 font-semibold">✓ Copied!</span>
                                </button>
                            </div>
                            <textarea
                                x-ref="cmdText"
                                readonly
                                rows="3"
                                class="block w-full px-3.5 py-2.5 rounded-[14px] bg-shell border border-border text-primary-500 font-mono text-[11px] select-all outline-hidden cursor-pointer"
                            >{{ $enrollInstallCommand }}</textarea>
                        </div>

                        <div class="flex justify-end pt-2">
                            <x-ui.button type="button" wire:click="$set('showEnrollModal', false)" variant="primary" size="sm">Done</x-ui.button>
                        </div>
                    </div>
                @else
                    <form wire:submit.prevent="generateEnrollToken" class="space-y-4">
                        <div>
                            <label class="block text-xs font-medium text-muted mb-1.5">Server Friendly Name</label>
                            <x-ui.input type="text" wire:model="enrollServerName" placeholder="e.g. EU-Node-02" />
                            @error('enrollServerName') <span class="text-rose-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                        </div>

                        <div>
                            <label class="block text-xs font-medium text-muted mb-1.5">Server Cluster / Group</label>
                            <x-ui.select wire:model="enrollServerGroupId">
                                <option value="">Default Cluster</option>
                                @foreach ($serverGroups as $group)
                                    <option value="{{ $group->id }}">{{ $group->name }} ({{ $group->location }})</option>
                                @endforeach
                            </x-ui.select>
                        </div>

                        <div class="flex items-center justify-end gap-3 pt-4 border-t border-border">
                            <x-ui.button type="button" wire:click="$set('showEnrollModal', false)" variant="ghost" size="sm">Cancel</x-ui.button>
                            <x-ui.button type="submit" variant="primary" size="sm">Generate Enrollment Token</x-ui.button>
                        </div>
                    </form>
                @endif
            </div>
        </div>
    @endif

    <!-- Server SFTP Diagnostic Modal -->
    @if ($showSftpDiagnosticModal && $selectedServer)
        <div class="fixed inset-0 z-50 overflow-y-auto bg-slate-950/60 backdrop-blur-xs flex items-center justify-center p-4">
            <div class="bg-card border border-border rounded-[24px] max-w-lg w-full p-6 shadow-2xl">
                <div class="flex items-center justify-between mb-3">
                    <h3 class="text-base font-semibold text-main">SFTP Configuration Diagnostic</h3>
                    <button type="button" wire:click="closeSftpDiagnosticModal" class="text-muted hover:text-main text-lg">&times;</button>
                </div>
                <p class="text-xs text-muted mb-4">
                    Evaluate effective OpenSSH configuration (<code class="text-primary-500 font-mono">sshd -T -C user=...</code>) on 
                    <span class="font-semibold text-main">{{ $selectedServer->name }}</span> ({{ $selectedServer->private_ip }}).
                </p>

                <form wire:submit.prevent="runSftpDiagnostic" class="space-y-4 mb-4">
                    <div>
                        <label class="block text-xs font-medium text-muted mb-1.5">Test Username</label>
                        <div class="flex gap-2">
                            <x-ui.input type="text" wire:model="sftpDiagnosticUsername" placeholder="e.g. admin263" class="font-mono text-xs flex-1" />
                            <x-ui.button type="submit" variant="primary" size="sm">
                                <span wire:loading.remove wire:target="runSftpDiagnostic">Run Diagnostic</span>
                                <span wire:loading wire:target="runSftpDiagnostic">Testing...</span>
                            </x-ui.button>
                        </div>
                        @error('sftpDiagnosticUsername') <span class="text-rose-500 text-xs mt-1 block">{{ $message }}</span> @enderror
                    </div>
                </form>

                @if ($sftpDiagnosticError)
                    <div class="p-3.5 rounded-[14px] bg-rose-500/10 border border-rose-500/20 text-xs text-rose-500 dark:text-rose-400 mb-4">
                        {{ $sftpDiagnosticError }}
                    </div>
                @endif

                @if ($sftpDiagnosticResult)
                    <div class="space-y-4">
                        <div class="grid grid-cols-2 gap-3 text-xs">
                            <div class="p-3 bg-shell rounded-[14px] border border-border">
                                <span class="text-muted block text-[11px] mb-1">User Exists on Host</span>
                                <x-ui.chip :variant="!empty($sftpDiagnosticResult['user_exists']) ? 'success' : 'danger'" size="sm">
                                    {{ !empty($sftpDiagnosticResult['user_exists']) ? 'Yes (UID exists)' : 'No (useradd needed)' }}
                                </x-ui.chip>
                            </div>
                            <div class="p-3 bg-shell rounded-[14px] border border-border">
                                <span class="text-muted block text-[11px] mb-1">Password Authentication</span>
                                <x-ui.chip :variant="strtolower($sftpDiagnosticResult['password_authentication'] ?? '') === 'yes' ? 'success' : 'danger'" size="sm">
                                    {{ $sftpDiagnosticResult['password_authentication'] ?? 'unknown' }}
                                </x-ui.chip>
                            </div>
                            <div class="p-3 bg-shell rounded-[14px] border border-border col-span-2">
                                <span class="text-muted block text-[11px] mb-1">ForceCommand</span>
                                <span class="font-mono text-xs font-semibold {{ str_contains($sftpDiagnosticResult['force_command'] ?? '', 'internal-sftp') ? 'text-emerald-500' : 'text-amber-500' }}">
                                    {{ $sftpDiagnosticResult['force_command'] ?: '(none)' }}
                                </span>
                            </div>
                            <div class="p-3 bg-shell rounded-[14px] border border-border col-span-2">
                                <span class="text-muted block text-[11px] mb-1">ChrootDirectory</span>
                                <span class="font-mono text-xs {{ empty($sftpDiagnosticResult['chroot_directory']) || $sftpDiagnosticResult['chroot_directory'] === 'none' ? 'text-emerald-500' : 'text-amber-500' }}">
                                    {{ empty($sftpDiagnosticResult['chroot_directory']) || $sftpDiagnosticResult['chroot_directory'] === 'none' ? 'none (Root-ownership conflict avoided)' : $sftpDiagnosticResult['chroot_directory'] }}
                                </span>
                            </div>
                        </div>

                        @if (!empty($sftpDiagnosticResult['effective_output']))
                            <div>
                                <span class="text-[11px] font-medium text-muted block mb-1">Raw Output</span>
                                <pre class="p-3 bg-shell text-main font-mono text-[11px] rounded-[14px] border border-border overflow-x-auto max-h-36">{{ $sftpDiagnosticResult['effective_output'] }}</pre>
                            </div>
                        @endif
                    </div>
                @endif

                <div class="flex justify-end pt-4 mt-4 border-t border-border">
                    <x-ui.button type="button" wire:click="closeSftpDiagnosticModal" variant="outline" size="sm">
                        Close
                    </x-ui.button>
                </div>
            </div>
        </div>
    @endif
</div>
