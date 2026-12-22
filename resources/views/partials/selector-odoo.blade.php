{{-- Selector de arriba: con qué Odoo se trabaja (vale para todos los usuarios, la cola y las tareas programadas) --}}
@php $enViejo = \App\Support\Instancia::trabajaEnViejo(); @endphp
<form method="POST" action="{{ route('trabajar.en') }}" class="{{ $clase }} shrink-0 items-center rounded-md bg-slate-100 p-0.5 text-xs font-semibold"
      title="Con qué Odoo trabaja el sistema">
    @csrf
    @foreach(['viejo' => true, 'nuevo' => false] as $valor => $esViejo)
        @php $activo = $enViejo === $esViejo; @endphp
        <button type="submit" name="en" value="{{ $valor }}"
                @if($activo) disabled aria-pressed="true"
                @else onclick="return confirm('¿Pasar a trabajar con el {{ \App\Support\Instancia::nombre($esViejo) }}? Vale para todos los usuarios y para las listas automáticas.')"
                @endif
                class="rounded px-2.5 py-1 {{ $activo ? ($esViejo ? 'bg-amber-500 text-white shadow-sm' : 'bg-brand-600 text-white shadow-sm') : 'text-slate-500 hover:text-slate-900' }}">
            {{ $esViejo ? 'Viejo' : 'Nuevo' }}
        </button>
    @endforeach
</form>
