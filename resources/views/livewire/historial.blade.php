<div class="space-y-6" @if($hayPasando) wire:poll.4s @endif>
    <x-cargando target="deshacer" />

    <div>
        <h1 class="page-title">Historial</h1>
        <p class="page-subtitle">
            Todas las cargas de precios. Las aplicadas se pueden deshacer y volver a los precios anteriores.
            @if($hayOtro) Cada una dice en qué Odoo se hizo, y las listas y facturas se pueden pasar al otro Odoo. @endif
        </p>
    </div>

    @if($mensaje)
        <div class="alert-success"><x-icon name="check" class="mt-0.5 h-4 w-4 shrink-0" /><span>{{ $mensaje }}</span></div>
    @endif
    @if($error)
        <div class="alert-error"><x-icon name="alert" class="mt-0.5 h-4 w-4 shrink-0" /><span>{{ $error }}</span></div>
    @endif

    <div class="card overflow-x-auto">
        <table class="table table-cards">
            <thead>
                <tr>
                    <th>Carga</th>
                    <th>Fecha</th>
                    <th class="!text-right">Renglones</th>
                    <th>Estado</th>
                    <th class="!text-right"></th>
                </tr>
            </thead>
            <tbody>
            @forelse($cargas as ['carga' => $c, 'viejo' => $cViejo, 'propia' => $propia])
                @php
                    $base = $cViejo ? 'viejo' : 'nuevo';
                    $nombreOtro = \App\Support\Instancia::nombre(!$cViejo);
                    $pasando = \App\Livewire\Historial::pasando($c);
                    $enLosDos = $c->aplicados_count > 0 && $c->en_otro_count >= $c->aplicados_count;
                @endphp
                <tr wire:key="c-{{ $base }}-{{ $c->id }}">
                    <td class="!align-middle">
                        <div class="font-medium text-slate-900">{{ $c->titulo }}@if($c->automatica_at) <span class="badge-blue">Automática</span>@endif</div>
                        <div class="max-w-xs truncate text-xs text-slate-500 max-md:max-w-full">{{ $c->archivo }}</div>
                        @if($hayOtro)
                            <div class="mt-1 flex flex-wrap items-center gap-1 text-xs">
                                <span class="rounded px-1.5 py-0.5 font-semibold {{ $cViejo ? 'bg-amber-100 text-amber-800' : 'bg-blue-100 text-blue-800' }}">{{ \App\Support\Instancia::nombre($cViejo) }}</span>
                                @if($c->en_otro_count > 0)
                                    <span class="rounded px-1.5 py-0.5 font-semibold {{ $cViejo ? 'bg-blue-100 text-blue-800' : 'bg-amber-100 text-amber-800' }}">
                                        {{ $enLosDos ? 'también en el' : 'en parte en el' }} {{ $nombreOtro }}
                                    </span>
                                @endif
                            </div>
                        @endif
                        @if($pasando)
                            <div class="mt-1 text-xs font-medium text-brand-700">Pasando al {{ $nombreOtro }}…</div>
                        @elseif($c->otro_resumen)
                            <div class="mt-1 max-w-md text-xs {{ $c->otro_estado === 'error' ? 'text-red-600' : 'text-slate-500' }}">
                                {{ $c->otro_resumen }}@if($c->otro_at) <span class="text-slate-400">({{ $c->otro_at->format('d/m H:i') }})</span>@endif
                            </div>
                        @endif
                    </td>
                    <td class="td-half !align-middle whitespace-nowrap text-slate-600" data-label="Fecha">{{ $c->created_at->format('d/m/Y H:i') }}</td>
                    <td class="td-half !align-middle text-right tabular-nums text-slate-600" data-label="Renglones">{{ number_format($c->items_count, 0, ',', '.') }}</td>
                    <td class="!align-middle whitespace-nowrap" data-label="Estado">
                        @if($c->estado === 'revision')
                            <span class="badge-yellow"><span class="dot bg-amber-500"></span>Sin aplicar</span>
                        @elseif($c->estado === 'aplicada')
                            <span class="badge-green"><span class="dot bg-emerald-500"></span>{{ $c->aplicados_count }} actualizados</span>
                            <div class="mt-0.5 text-xs text-slate-400">{{ $c->aplicada_at?->format('d/m H:i') }}</div>
                        @elseif($c->estado === 'aplicando')
                            <span class="badge-blue"><span class="dot bg-brand-500"></span>Actualizando {{ $c->progreso_hecho }} de {{ $c->progreso_total }}</span>
                        @else
                            <span class="badge-gray"><span class="dot bg-slate-400"></span>Deshecha</span>
                            <div class="mt-0.5 text-xs text-slate-400">{{ $c->deshecha_at?->format('d/m H:i') }}</div>
                        @endif
                    </td>
                    <td class="!align-middle">
                        <div class="flex flex-wrap justify-end gap-2 max-md:justify-start max-md:[&>*]:flex-1 max-md:[&>*]:py-2">
                            @if($hayOtro && \App\Livewire\Historial::sePuedePasar($c) && !$enLosDos && !$pasando)
                                <button wire:click="pasar({{ $c->id }}, '{{ $base }}')"
                                        wire:confirm="Se va a escribir en el {{ $nombreOtro }} el costo de los productos que actualizó esta carga{{ $c->es_factura ? ', y sumar el stock que ingresó' : '' }}. Cada producto se busca ahí por código de barras, referencia o nombre igual. ¿Confirmás?"
                                        class="btn-secondary px-3 py-1.5 text-xs">Pasar al {{ $nombreOtro }}</button>
                            @endif
                            @if(!$propia)
                                <span class="self-center text-xs text-slate-400">Para verla, elegí {{ $cViejo ? 'Viejo' : 'Nuevo' }} arriba</span>
                            @elseif($c->estado === 'revision')
                                <a href="{{ \App\Support\Instancia::ruta('revisar', $c) }}" class="btn-primary px-3 py-1.5 text-xs">Continuar</a>
                                <button wire:click="eliminar({{ $c->id }})" wire:confirm="¿Borrar esta carga? No modifica Odoo." class="btn-ghost px-3 py-1.5 text-xs">Borrar</button>
                            @elseif($c->estado === 'aplicada')
                                <a href="{{ \App\Support\Instancia::ruta('revisar', $c) }}" class="btn-secondary px-3 py-1.5 text-xs">Ver</a>
                                <button wire:click="deshacer({{ $c->id }})"
                                        wire:confirm="Se van a restaurar en Odoo los precios que había antes de esta carga{{ $c->en_otro_count > 0 ? ' (también en el ' . $nombreOtro . ')' : '' }}. ¿Confirmás?"
                                        class="btn-danger px-3 py-1.5 text-xs"><x-icon name="undo" class="h-3.5 w-3.5" /> Deshacer</button>
                            @else
                                <a href="{{ \App\Support\Instancia::ruta('revisar', $c) }}" class="btn-secondary px-3 py-1.5 text-xs">Ver</a>
                            @endif
                        </div>
                    </td>
                </tr>
            @empty
                <tr><td colspan="5" class="!py-12 text-center text-sm text-slate-500">Todavía no hay cargas.</td></tr>
            @endforelse
            </tbody>
        </table>
    </div>

    {{ $cargas->links() }}
</div>
