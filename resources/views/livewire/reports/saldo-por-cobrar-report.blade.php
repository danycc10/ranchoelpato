<div class="max-w-7xl mx-auto p-4 space-y-6">
    @php($totales = $this->totales)

    {{-- Header --}}
    <div class="flex flex-col md:flex-row md:items-end md:justify-between gap-3">
        <div>
            <h1 class="text-2xl font-black">Por cobrar por fraccionamiento</h1>
            <p class="text-gray-600">
                Lo que falta por recibir de las cuotas de los contratos vigentes, al {{ now()->format('d/m/Y') }}.
            </p>
        </div>

        <div class="flex flex-wrap gap-2">
            <a href="{{ route('reportes.index') }}"
                class="rounded-xl border px-4 py-2 hover:bg-gray-50">
                ← Volver
            </a>

            <button wire:click="exportExcel"
                type="button"
                @disabled($this->porFraccionamiento->isEmpty())
                class="rounded-xl bg-black text-white px-4 py-2 font-semibold hover:opacity-90 disabled:opacity-40">
                Exportar Excel
            </button>
        </div>
    </div>

    {{-- Filtros --}}
    <div class="bg-white rounded-2xl border p-4">
        <div class="grid grid-cols-1 md:grid-cols-3 gap-4">
            <div>
                <label class="text-sm text-gray-600">Propietario</label>
                <select wire:model.live="propietarioId" class="block w-full rounded-xl border px-3 py-2">
                    <option value="">Todos</option>
                    @foreach($this->propietarios as $p)
                        <option value="{{ $p->id }}">{{ $p->nombre }}</option>
                    @endforeach
                </select>
            </div>

            <div>
                <label class="text-sm text-gray-600">Contratos</label>
                <select wire:model.live="tipo" class="block w-full rounded-xl border px-3 py-2">
                    <option value="terreno">Terrenos</option>
                    <option value="servicio">Servicios</option>
                    <option value="todos">Terrenos y servicios</option>
                </select>
            </div>
        </div>

        <div class="mt-3 text-xs text-gray-500">
            Cuenta contratos activos, morosos y liquidados con cuotas sin pagar. No entran cancelados, donaciones,
            casos especiales ni cuotas anuladas. Lo condonado ya no se cuenta como pendiente.
        </div>
    </div>

    {{-- Resumen --}}
    <div class="grid grid-cols-2 md:grid-cols-4 gap-4">
        <div class="bg-white rounded-2xl border p-4">
            <div class="text-xs uppercase tracking-wide text-gray-500">Total por cobrar</div>
            <div class="text-2xl font-black mt-1">${{ number_format($totales['total'], 2) }}</div>
            <div class="text-sm text-gray-600 mt-1">
                {{ number_format($totales['cuotas']) }} {{ $totales['cuotas'] === 1 ? 'cuota' : 'cuotas' }} pendientes
            </div>
        </div>

        <div class="bg-white rounded-2xl border p-4">
            <div class="text-xs uppercase tracking-wide text-gray-500">Ya vencido</div>
            <div class="text-2xl font-black mt-1 text-red-700">${{ number_format($totales['vencido'], 2) }}</div>
            <div class="text-sm text-gray-600 mt-1">
                {{ number_format($totales['cuotas_vencidas']) }} {{ $totales['cuotas_vencidas'] === 1 ? 'cuota' : 'cuotas' }} hasta hoy
            </div>
        </div>

        <div class="bg-white rounded-2xl border p-4">
            <div class="text-xs uppercase tracking-wide text-gray-500">Por vencer</div>
            <div class="text-2xl font-black mt-1">${{ number_format($totales['por_vencer'], 2) }}</div>
            <div class="text-sm text-gray-600 mt-1">
                @if($totales['ultima_cuota'])
                    Última cuota {{ \Illuminate\Support\Carbon::parse($totales['ultima_cuota'])->format('d/m/Y') }}
                @else
                    —
                @endif
            </div>
        </div>

        <div class="bg-white rounded-2xl border p-4">
            <div class="text-xs uppercase tracking-wide text-gray-500">Contratos con saldo</div>
            <div class="text-2xl font-black mt-1">{{ number_format($totales['contratos']) }}</div>
            <div class="text-sm text-gray-600 mt-1">
                {{ number_format($this->porFraccionamiento->count()) }}
                {{ $this->porFraccionamiento->count() === 1 ? 'fraccionamiento' : 'fraccionamientos' }}
            </div>
        </div>
    </div>

    {{-- Por fraccionamiento --}}
    <div class="bg-white rounded-2xl border overflow-hidden">
        <div class="px-4 py-3 border-b flex items-center justify-between gap-3">
            <div class="font-bold">Por fraccionamiento</div>
            <div class="text-xs text-gray-500">Toca un fraccionamiento para ver sus contratos.</div>
        </div>

        <div class="overflow-x-auto">
            <table class="min-w-full text-sm">
                <thead class="bg-gray-50">
                    <tr class="text-left">
                        <th class="px-4 py-2">Fraccionamiento</th>
                        <th class="px-4 py-2 text-right">Contratos</th>
                        <th class="px-4 py-2 text-right">Cuotas</th>
                        <th class="px-4 py-2 text-right">Vencido</th>
                        <th class="px-4 py-2 text-right">Por vencer</th>
                        <th class="px-4 py-2 text-right">Total por cobrar</th>
                        <th class="px-4 py-2 text-right">% del total</th>
                        <th class="px-4 py-2 text-right">Última cuota</th>
                    </tr>
                </thead>
                <tbody>
                    @forelse($this->porFraccionamiento as $f)
                        @php($elegido = $fraccionamientoId === $f['fraccionamiento_id'])
                        <tr class="border-t cursor-pointer {{ $elegido ? 'bg-emerald-50' : 'hover:bg-gray-50' }}"
                            wire:key="finca-{{ $f['fraccionamiento_id'] }}"
                            wire:click="verFraccionamiento({{ $f['fraccionamiento_id'] }})">
                            <td class="px-4 py-2 font-semibold">
                                <span class="text-gray-400 mr-1">{{ $elegido ? '▾' : '▸' }}</span>{{ $f['nombre'] }}
                            </td>
                            <td class="px-4 py-2 text-right">{{ number_format($f['contratos']) }}</td>
                            <td class="px-4 py-2 text-right">{{ number_format($f['cuotas']) }}</td>
                            <td class="px-4 py-2 text-right whitespace-nowrap {{ $f['vencido'] > 0 ? 'text-red-700 font-semibold' : 'text-gray-400' }}">
                                ${{ number_format($f['vencido'], 2) }}
                            </td>
                            <td class="px-4 py-2 text-right whitespace-nowrap">${{ number_format($f['por_vencer'], 2) }}</td>
                            <td class="px-4 py-2 text-right whitespace-nowrap font-black">${{ number_format($f['total'], 2) }}</td>
                            <td class="px-4 py-2 text-right text-gray-600">
                                {{ $totales['total'] > 0 ? number_format($f['total'] / $totales['total'] * 100, 1) : '0.0' }}%
                            </td>
                            <td class="px-4 py-2 text-right whitespace-nowrap text-gray-600">
                                {{ $f['ultima_cuota'] ? \Illuminate\Support\Carbon::parse($f['ultima_cuota'])->format('m/Y') : '—' }}
                            </td>
                        </tr>
                    @empty
                        <tr>
                            <td colspan="8" class="px-4 py-10 text-center text-gray-500">
                                No hay nada por cobrar con esos filtros.
                            </td>
                        </tr>
                    @endforelse
                </tbody>

                @if($this->porFraccionamiento->count() > 1)
                    <tfoot class="bg-gray-50 font-black">
                        <tr class="border-t">
                            <td class="px-4 py-2">Total</td>
                            <td class="px-4 py-2 text-right">{{ number_format($totales['contratos']) }}</td>
                            <td class="px-4 py-2 text-right">{{ number_format($totales['cuotas']) }}</td>
                            <td class="px-4 py-2 text-right whitespace-nowrap text-red-700">${{ number_format($totales['vencido'], 2) }}</td>
                            <td class="px-4 py-2 text-right whitespace-nowrap">${{ number_format($totales['por_vencer'], 2) }}</td>
                            <td class="px-4 py-2 text-right whitespace-nowrap">${{ number_format($totales['total'], 2) }}</td>
                            <td class="px-4 py-2 text-right">100%</td>
                            <td class="px-4 py-2"></td>
                        </tr>
                    </tfoot>
                @endif
            </table>
        </div>
    </div>

    {{-- Por año y mes: tabla dinámica, cada año se abre en sus meses --}}
    @php($pivote = $this->pivote)
    @if(count($pivote['anios']))
        @php($celdasComunes = ['anios' => $pivote['anios'], 'aniosAbiertos' => $aniosAbiertos, 'mesActual' => now()->format('Y-m'), 'anioActual' => (int) now()->year])
        <div class="bg-white rounded-2xl border overflow-hidden">
            <div class="px-4 py-3 border-b flex flex-col md:flex-row md:items-center md:justify-between gap-1">
                <div class="font-bold">Por año y mes</div>
                <div class="text-xs text-gray-500">
                    Toca un año para abrirlo en sus meses. Cada cuota cuenta en el mes en que vence; en rojo, lo que ya venció.
                </div>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50">
                        <tr>
                            <th rowspan="2" class="px-4 py-2 text-left sticky left-0 z-10 bg-gray-50">Fraccionamiento</th>
                            @foreach($pivote['anios'] as $anio)
                                @php($abierto = in_array($anio, $aniosAbiertos, true))
                                <th @if($abierto) colspan="13" @else rowspan="2" @endif
                                    wire:click="abrirAnio({{ $anio }})"
                                    wire:key="pivote-anio-{{ $anio }}"
                                    class="px-3 py-2 border-l cursor-pointer select-none whitespace-nowrap hover:bg-gray-100 {{ $abierto ? 'text-center' : 'text-right' }}">
                                    <span class="text-gray-400">{{ $abierto ? '▾' : '▸' }}</span> {{ $anio }}
                                </th>
                            @endforeach
                            <th rowspan="2" class="px-4 py-2 text-right border-l">Total</th>
                        </tr>
                        <tr>
                            @foreach($pivote['anios'] as $anio)
                                @if(in_array($anio, $aniosAbiertos, true))
                                    @foreach(\App\Livewire\Reports\SaldoPorCobrarReport::MESES as $mes => $nombreMes)
                                        <th class="px-3 py-1 text-right text-xs font-semibold text-gray-600 {{ $mes === 1 ? 'border-l' : '' }}">
                                            {{ mb_substr($nombreMes, 0, 3) }}
                                        </th>
                                    @endforeach
                                    <th class="px-3 py-1 text-right text-xs font-semibold text-gray-600 border-l">Total {{ $anio }}</th>
                                @endif
                            @endforeach
                        </tr>
                    </thead>

                    <tbody>
                        @foreach($this->porFraccionamiento as $f)
                            @php($elegido = $fraccionamientoId === $f['fraccionamiento_id'])
                            <tr class="border-t {{ $elegido ? 'bg-emerald-50' : 'hover:bg-gray-50' }}" wire:key="pivote-finca-{{ $f['fraccionamiento_id'] }}">
                                <td class="px-4 py-2 font-semibold whitespace-nowrap sticky left-0 z-10 cursor-pointer {{ $elegido ? 'bg-emerald-50' : 'bg-white' }}"
                                    wire:click="verFraccionamiento({{ $f['fraccionamiento_id'] }})">
                                    {{ $f['nombre'] }}
                                </td>
                                @include('livewire.reports.partials.pivote-por-cobrar-celdas', $celdasComunes + [
                                    'datos' => $pivote['celdas'][$f['fraccionamiento_id']] ?? [],
                                ])
                                <td class="px-4 py-2 text-right whitespace-nowrap border-l font-black">${{ number_format($f['total'], 2) }}</td>
                            </tr>
                        @endforeach
                    </tbody>

                    @if($this->porFraccionamiento->count() > 1)
                        <tfoot class="bg-gray-50 font-black">
                            <tr class="border-t">
                                <td class="px-4 py-2 sticky left-0 z-10 bg-gray-50">Total</td>
                                @include('livewire.reports.partials.pivote-por-cobrar-celdas', $celdasComunes + [
                                    'datos' => $pivote['totales'],
                                ])
                                <td class="px-4 py-2 text-right whitespace-nowrap border-l">${{ number_format($totales['total'], 2) }}</td>
                            </tr>
                        </tfoot>
                    @endif
                </table>
            </div>
        </div>
    @endif

    {{-- Detalle del fraccionamiento elegido --}}
    @if($fraccionamientoId !== null)
        @php($contratos = $this->contratos)
        @php($verTerreno = auth()->user()->can('contratos.ver_detalle'))
        @php($verServicio = auth()->user()->can('contratos_servicios.ver_detalle'))

        <div class="bg-white rounded-2xl border overflow-hidden">
            <div class="px-4 py-3 border-b flex items-center justify-between gap-3">
                <div class="font-bold">
                    {{ $this->fraccionamientoNombre ?? 'Fraccionamiento' }}
                    <span class="text-gray-500 font-normal">· {{ number_format($contratos->count()) }} contratos con saldo</span>
                </div>
                <button type="button" wire:click="verFraccionamiento(null)" class="text-sm text-gray-600 hover:underline">
                    Cerrar
                </button>
            </div>

            <div class="overflow-x-auto">
                <table class="min-w-full text-sm">
                    <thead class="bg-gray-50">
                        <tr class="text-left">
                            <th class="px-4 py-2">Contrato / Lote</th>
                            <th class="px-4 py-2">Cliente</th>
                            <th class="px-4 py-2 text-right">Cuotas</th>
                            <th class="px-4 py-2 text-right">Vencido</th>
                            <th class="px-4 py-2 text-right">Por vencer</th>
                            <th class="px-4 py-2 text-right">Total por cobrar</th>
                            <th class="px-4 py-2 text-right">Termina</th>
                        </tr>
                    </thead>
                    <tbody>
                        @forelse($contratos as $c)
                            @php($puedeVer = $c['tipo'] === 'servicio' ? $verServicio : $verTerreno)
                            @php($url = $c['tipo'] === 'servicio' ? route('admin.contratos-servicios.show', $c['uuid']) : route('admin.contratos.show', $c['uuid']))
                            <tr class="border-t hover:bg-gray-50" wire:key="contrato-{{ $c['id'] }}">
                                <td class="px-4 py-2">
                                    <div class="font-semibold">
                                        @if($puedeVer)
                                            <a href="{{ $url }}" class="text-blue-700 hover:underline">{{ $c['folio'] ?: '—' }}</a>
                                        @else
                                            {{ $c['folio'] ?: '—' }}
                                        @endif
                                        @if($c['tipo'] === 'servicio')
                                            <span class="ml-1 text-xs font-normal text-gray-500">{{ $c['servicio_tipo'] ?: 'servicio' }}</span>
                                        @endif
                                        @if($c['estatus'] === 'moroso')
                                            <span class="ml-1 text-xs font-bold text-red-700">MOROSO</span>
                                        @endif
                                    </div>
                                    <div class="text-xs text-gray-500">MZ {{ $c['manzana'] ?? '—' }} · LT {{ $c['lote'] ?? '—' }}</div>
                                </td>
                                <td class="px-4 py-2">{{ $c['cliente'] ?: '—' }}</td>
                                <td class="px-4 py-2 text-right whitespace-nowrap">
                                    {{ number_format($c['cuotas']) }}
                                    @if($c['cuotas_vencidas'])
                                        <div class="text-xs text-red-700">{{ $c['cuotas_vencidas'] }} vencidas</div>
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-right whitespace-nowrap">
                                    @if($c['vencido'] > 0)
                                        <div class="font-semibold text-red-700">${{ number_format($c['vencido'], 2) }}</div>
                                        <div class="text-xs text-gray-500">desde {{ \Illuminate\Support\Carbon::parse($c['debe_desde'])->format('d/m/Y') }}</div>
                                    @else
                                        <span class="text-gray-400">$0.00</span>
                                    @endif
                                </td>
                                <td class="px-4 py-2 text-right whitespace-nowrap">${{ number_format($c['por_vencer'], 2) }}</td>
                                <td class="px-4 py-2 text-right whitespace-nowrap font-black">${{ number_format($c['total'], 2) }}</td>
                                <td class="px-4 py-2 text-right whitespace-nowrap text-gray-600">
                                    {{ $c['ultima_cuota'] ? \Illuminate\Support\Carbon::parse($c['ultima_cuota'])->format('d/m/Y') : '—' }}
                                </td>
                            </tr>
                        @empty
                            <tr>
                                <td colspan="7" class="px-4 py-10 text-center text-gray-500">
                                    Este fraccionamiento no tiene nada por cobrar con esos filtros.
                                </td>
                            </tr>
                        @endforelse
                    </tbody>
                </table>
            </div>
        </div>
    @endif
</div>
