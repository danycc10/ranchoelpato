{{--
    Las celdas de un renglón de la tabla por año y mes.
    $datos: [año => ['total' => x, 'meses' => [mes => x]]]
--}}
@foreach($anios as $anio)
    @php($celda = $datos[$anio] ?? null)

    @if(in_array($anio, $aniosAbiertos, true))
        @foreach(\App\Livewire\Reports\SaldoPorCobrarReport::MESES as $mes => $nombreMes)
            @php($monto = $celda['meses'][$mes] ?? 0)
            @php($periodo = sprintf('%d-%02d', $anio, $mes))
            <td class="px-3 py-2 text-right whitespace-nowrap
                {{ $mes === 1 ? 'border-l' : '' }}
                {{ $periodo === $mesActual ? 'bg-amber-50' : '' }}
                {{ $monto > 0 && $periodo < $mesActual ? 'text-red-700' : '' }}"
                @if($monto > 0) title="{{ $nombreMes }} {{ $anio }}: ${{ number_format($monto, 2) }}" @endif>
                @if($monto > 0)
                    ${{ number_format($monto, 0) }}
                @else
                    <span class="text-gray-300">—</span>
                @endif
            </td>
        @endforeach
    @endif

    @php($totalAnio = $celda['total'] ?? 0)
    <td class="px-3 py-2 text-right whitespace-nowrap border-l font-semibold bg-gray-50/60
        {{ $totalAnio > 0 && $anio < $anioActual ? 'text-red-700' : '' }}"
        @if($totalAnio > 0) title="{{ $anio }}: ${{ number_format($totalAnio, 2) }}" @endif>
        @if($totalAnio > 0)
            ${{ number_format($totalAnio, 0) }}
        @else
            <span class="text-gray-300">—</span>
        @endif
    </td>
@endforeach
