<?php

namespace App\Console\Commands;

use App\Models\AbonoCapital;
use App\Models\Contrato;
use App\Models\ContratoHistorial;
use App\Models\Cuota;
use Carbon\Carbon;
use Illuminate\Console\Command;
use Illuminate\Support\Collection;
use Illuminate\Support\Facades\DB;

/**
 * Completa el calendario de los contratos cuyas cuotas suman menos que el
 * saldo inicial: al darlos de alta se borró una cuota del calendario manual
 * para mover la fecha del primer pago.
 *
 * Las fechas existentes no se tocan. La última cuota sube hasta el monto de
 * pago y lo que falte se agrega al final, como lo habría generado el alta.
 */
class CompletarCuotasFaltantes extends Command
{
    protected $signature = 'app:completar-cuotas-faltantes
        {--contrato=* : ID de contrato a revisar (se puede repetir)}
        {--desde=2026-04-01 : Solo contratos creados desde esta fecha}
        {--aplicar : Guarda los cambios; sin esta opción solo muestra qué haría}';

    protected $description = 'Agrega al final del calendario las cuotas que faltan para llegar al saldo inicial.';

    public function handle(): int
    {
        $planes = $this->contratos()->map(fn (Contrato $c) => $this->planear($c));

        if ($planes->isEmpty()) {
            $this->info('No hay contratos con cuotas faltantes.');

            return self::SUCCESS;
        }

        $this->table(
            ['ID', 'Folio', 'Saldo inicial', 'Suman cuotas', 'Faltan', 'Saldo actual', 'Cambio', 'Resultado'],
            $planes->map(fn (array $p) => [
                $p['contrato']->id,
                $p['contrato']->folio_contrato,
                $this->dinero($p['saldo_inicial']),
                $this->dinero($p['suma']),
                $this->dinero($p['faltan']),
                $this->dinero($p['saldo_actual'])
                    .($p['ajuste_saldo'] > 0 ? ' → '.$this->dinero($p['saldo_actual'] + $p['ajuste_saldo']) : ''),
                $p['descripcion'],
                $p['motivo'] ? 'REVISAR: '.$p['motivo'] : 'OK',
            ])->all()
        );

        $corregibles = $planes->whereNull('motivo');

        $this->line(sprintf('%d se pueden corregir, %d para revisar a mano.', $corregibles->count(), $planes->count() - $corregibles->count()));

        if (! $this->option('aplicar')) {
            $this->warn('No se guardó nada. Vuelve a correrlo con --aplicar para corregir los marcados OK.');

            return self::SUCCESS;
        }

        foreach ($corregibles as $plan) {
            $this->aplicar($plan['contrato']->id);
        }

        $this->info("Se corrigieron {$corregibles->count()} contratos.");

        return self::SUCCESS;
    }

    /** @return Collection<int, Contrato> */
    protected function contratos(): Collection
    {
        $ids = array_filter(array_map('intval', (array) $this->option('contrato')));

        return Contrato::query()
            ->when($ids, fn ($q) => $q->whereIn('id', $ids))
            ->when(! $ids, fn ($q) => $q->where('created_at', '>=', Carbon::parse($this->option('desde'))->startOfDay()))
            ->where('saldo_inicial', '>', 0)
            ->whereHas('cuotas')
            ->with(['cuotas' => fn ($q) => $q->orderBy('numero')])
            ->orderBy('id')
            ->get()
            ->filter(fn (Contrato $c) => $this->faltante($c) >= 0.01)
            ->values();
    }

    protected function faltante(Contrato $contrato): float
    {
        return round((float) $contrato->saldo_inicial - (float) $contrato->cuotas->sum('monto'), 2);
    }

    /**
     * Qué cambiaría en el contrato, o por qué no se puede corregir solo.
     */
    protected function planear(Contrato $contrato): array
    {
        $cuotas = $contrato->cuotas;
        $faltan = $this->faltante($contrato);
        $montoPago = round((float) $contrato->monto_pago, 2);

        $plan = [
            'contrato' => $contrato,
            'saldo_inicial' => round((float) $contrato->saldo_inicial, 2),
            'suma' => round((float) $cuotas->sum('monto'), 2),
            'faltan' => $faltan,
            'saldo_actual' => round((float) $contrato->saldo_actual, 2),
            'ajuste_saldo' => 0.0,
            'subir' => null,
            'nuevas' => [],
            'descripcion' => '—',
            'motivo' => null,
        ];

        $motivo = match (true) {
            in_array($contrato->estatus, ['cancelado', 'donacion', 'liquidado'], true) => "contrato {$contrato->estatus}",
            $montoPago <= 0 => 'sin monto de pago',
            $contrato->promocion?->tipo === 'cuotas_fijas' => 'promoción de cuotas fijas',
            AbonoCapital::query()->where('contrato_id', $contrato->id)->whereNull('anulado_at')->exists() => 'tiene abono a capital',
            $cuotas->contains(fn (Cuota $c) => $c->estatus === 'anulada') => 'tiene cuotas anuladas',
            (bool) $cuotas->last()?->es_anualidad => 'la última cuota es anualidad',
            default => $this->hueco($contrato, $cuotas),
        };

        if ($motivo) {
            return ['motivo' => $motivo] + $plan;
        }

        // Primero se completa la última cuota, si aún no tiene pagos.
        $ultima = $cuotas->last();
        $restante = $faltan;

        if ($this->sinPagos($ultima) && (float) $ultima->monto < $montoPago) {
            $sube = min($restante, round($montoPago - (float) $ultima->monto, 2));
            $plan['subir'] = ['id' => $ultima->id, 'numero' => $ultima->numero, 'antes' => (float) $ultima->monto, 'despues' => round((float) $ultima->monto + $sube, 2)];
            $restante = round($restante - $sube, 2);
        }

        // Lo que sobre va en cuotas nuevas, un periodo después de la última.
        $fecha = Carbon::parse($ultima->fecha_vencimiento);
        $numero = (int) $ultima->numero;

        while ($restante >= 0.01) {
            $fecha = $this->siguiente($fecha, $contrato->frecuencia);
            $monto = min($restante, $montoPago);
            $plan['nuevas'][] = ['numero' => ++$numero, 'fecha' => $fecha->toDateString(), 'monto' => $monto];
            $restante = round($restante - $monto, 2);
        }

        // El saldo actual ya debe coincidir con lo pendiente una vez completas
        // las cuotas. Si se recalculó desde las cuotas incompletas (al anular
        // un recibo), le falta lo mismo que a ellas y también se corrige.
        $pendiente = round($this->pendiente($cuotas) + $faltan, 2);

        if (abs($pendiente - $plan['saldo_actual']) >= 0.01) {
            if (abs($pendiente - $faltan - $plan['saldo_actual']) >= 0.01) {
                return ['motivo' => 'el saldo actual no cuadra con lo pendiente ('.$this->dinero($pendiente).')'] + $plan;
            }

            $plan['ajuste_saldo'] = $faltan;
        }

        $partes = [];

        if ($plan['subir']) {
            $partes[] = "#{$plan['subir']['numero']} {$this->dinero($plan['subir']['antes'])}→{$this->dinero($plan['subir']['despues'])}";
        }

        foreach ($plan['nuevas'] as $nueva) {
            $partes[] = "+#{$nueva['numero']} {$this->dinero($nueva['monto'])} ".Carbon::parse($nueva['fecha'])->format('d/m/Y');
        }

        $plan['descripcion'] = implode('; ', $partes);

        return $plan;
    }

    /**
     * Si el calendario salta un periodo o la numeración se brinca, la cuota
     * no faltó al principio y no se sabe dónde va: se revisa a mano.
     */
    protected function hueco(Contrato $contrato, Collection $cuotas): ?string
    {
        $regulares = $cuotas->reject(fn (Cuota $c) => $c->es_anualidad)->values();

        foreach ($cuotas->values() as $i => $cuota) {
            if ((int) $cuota->numero !== $i + 1) {
                return 'la numeración se brinca en la cuota '.($i + 1);
            }
        }

        for ($i = 1; $i < $regulares->count(); $i++) {
            $antes = Carbon::parse($regulares[$i - 1]->fecha_vencimiento);
            $despues = Carbon::parse($regulares[$i]->fecha_vencimiento);

            $seguido = $contrato->frecuencia === 'semanal'
                ? (int) $antes->diffInDays($despues) === 7
                : ($despues->year * 12 + $despues->month) - ($antes->year * 12 + $antes->month) === 1;

            if (! $seguido) {
                return 'hueco entre '.$antes->format('d/m/Y').' y '.$despues->format('d/m/Y');
            }
        }

        return null;
    }

    protected function aplicar(int $contratoId): void
    {
        DB::transaction(function () use ($contratoId) {
            $contrato = Contrato::query()
                ->lockForUpdate()
                ->with(['cuotas' => fn ($q) => $q->orderBy('numero')])
                ->findOrFail($contratoId);

            // Se vuelve a planear con los datos bloqueados: entre la vista
            // previa y ahora pudo entrar un pago.
            $plan = $this->planear($contrato);

            if ($plan['motivo'] || $plan['faltan'] < 0.01) {
                $this->warn("Contrato {$contrato->id}: ya no se corrigió ({$plan['motivo']}).");

                return;
            }

            if ($plan['subir']) {
                Cuota::query()->findOrFail($plan['subir']['id'])->update(['monto' => $plan['subir']['despues']]);
            }

            foreach ($plan['nuevas'] as $nueva) {
                Cuota::query()->create([
                    'contrato_id' => $contrato->id,
                    'numero' => $nueva['numero'],
                    'fecha_vencimiento' => $nueva['fecha'],
                    'monto' => $nueva['monto'],
                    'pagado_total' => 0,
                    'recargo_aplicado' => 0,
                    'estatus' => 'pendiente',
                    'es_anualidad' => false,
                ]);
            }

            $saldoAnterior = $plan['saldo_actual'];

            if ($plan['ajuste_saldo'] > 0) {
                $contrato->update(['saldo_actual' => round($saldoAnterior + $plan['ajuste_saldo'], 2)]);
            }

            ContratoHistorial::create([
                'contrato_id' => $contrato->id,
                'user_id' => null,
                'tipo' => 'correccion_cuotas_faltantes',
                'antes' => ['suma_cuotas' => $plan['suma'], 'saldo_actual' => $saldoAnterior],
                'despues' => [
                    'suma_cuotas' => $plan['saldo_inicial'],
                    'saldo_actual' => round($saldoAnterior + $plan['ajuste_saldo'], 2),
                    'cuota_completada' => $plan['subir'],
                    'cuotas_nuevas' => $plan['nuevas'],
                ],
                'saldo_anterior' => $saldoAnterior,
                'saldo_nuevo' => round($saldoAnterior + $plan['ajuste_saldo'], 2),
                'cuotas_eliminadas' => 0,
                'cuotas_creadas' => count($plan['nuevas']),
                'nota' => 'Se completaron las cuotas que faltaban para sumar el saldo inicial (se había borrado una cuota del calendario manual al dar de alta). '.$plan['descripcion'],
            ]);

            $this->line("Contrato {$contrato->id} ({$contrato->folio_contrato}): {$plan['descripcion']}");
        });
    }

    protected function sinPagos(Cuota $cuota): bool
    {
        return in_array($cuota->estatus, ['pendiente', 'vencida'], true)
            && (float) ($cuota->pagado_total ?? 0) <= 0
            && (float) ($cuota->condonado_total ?? 0) <= 0;
    }

    /** Lo que aún se debe en las cuotas, como lo recalcula el sistema al anular un pago. */
    protected function pendiente(Collection $cuotas): float
    {
        return (float) $cuotas->sum(fn (Cuota $c) => max(0,
            (float) $c->monto - (float) ($c->pagado_total ?? 0) - (float) ($c->condonado_total ?? 0)
        ));
    }

    protected function siguiente(Carbon $fecha, ?string $frecuencia): Carbon
    {
        return $frecuencia === 'semanal'
            ? $fecha->copy()->addWeek()
            : $fecha->copy()->addMonthNoOverflow();
    }

    protected function dinero(float $monto): string
    {
        return '$'.number_format($monto, 2);
    }
}
