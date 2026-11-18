<?php

namespace App\Http\Controllers;

use App\Models\Cuota;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Hash;

class SocioController extends Controller
{
    /**
     * Dashboard: saldo, profile info, last 10 transactions.
     */
    public function dashboard(Request $request)
    {
        $socio = $request->user()->socio;

        $movimientos = $this->getMovimientos($socio);

        $cuotasPendientes = Cuota::where('estado', 'pendiente')
            ->whereHas('transaccion', function ($q) use ($socio) {
                $q->where('socio_id', $socio->id);
            })
            ->with(['transaccion.prestador:id,nombre', 'periodo:id,nombre'])
            ->orderBy('periodo_id')
            ->get();

        $prestamosVigentes = $socio->prestamos()
            ->where('estado', 'vigente')
            ->with(['cuotasPrestamo.periodo:id,nombre'])
            ->get();

        return response()->json([
            'success' => true,
            'data'    => [
                'saldo_disponible'  => $socio->saldo_disponible,
                'nombre'            => $socio->nombre,
                'apellido'          => $socio->apellido,
                'legajo'            => $socio->legajo,
                'estado'            => $socio->estado,
                'movimientos'       => $movimientos->take(10),
                'cuotas_pendientes' => $cuotasPendientes,
                'prestamos_vigentes'=> $prestamosVigentes,
                'avisos_tope_24h'   => $socio->avisosTopePostDeposito(),
            ],
        ]);
    }

    private function getMovimientos($socio)
    {
        $movs = collect();

        // ── Acreditaciones (depósitos) ──
        foreach ($socio->acreditaciones as $a) {
            $movs->push([
                'id'     => 'a_'.$a->id,
                'tipo'   => 'acreditacion',
                'titulo' => 'Depósito de saldo',
                'monto'  => $a->monto,
                'signo'  => '+',
                'estado' => 'completado',
                'fecha'  => $a->created_at->toIso8601String(),
            ]);
        }

        // ── Compras de 1 pago (excluir tipo='manual' que son cargas viejas) ──
        foreach ($socio->transacciones()->where('es_cuotas', false)->with('prestador')->get() as $t) {
            $movs->push([
                'id'     => 't_'.$t->id,
                'tipo'   => 'compra',
                'titulo' => 'Compra en ' . ($t->prestador->nombre ?? 'Negocio'),
                'monto'  => $t->monto_total,
                'signo'  => '-',
                'estado' => $t->estado,
                'fecha'  => $t->created_at->toIso8601String(),
                'detalle' => $t->detalle,
            ]);

            if ($t->estado === 'anulada') {
                $sinReintegro = str_contains($t->motivo_anulacion ?? '', '(Sin reintegro)');
                $movs->push([
                    'id'     => 't_anul_'.$t->id,
                    'tipo'   => 'acreditacion',
                    'titulo' => $sinReintegro 
                                ? 'Anulación de compra sin reintegro (' . ($t->prestador->nombre ?? 'Negocio') . ')'
                                : 'Reintegro por anulación (' . ($t->prestador->nombre ?? 'Negocio') . ')',
                    'monto'  => $sinReintegro ? 0 : $t->monto_total,
                    'signo'  => $sinReintegro ? '' : '+',
                    'estado' => $sinReintegro ? 'aplicado' : 'devuelto',
                    'fecha'  => $t->updated_at->toIso8601String(),
                    'detalle' => $t->motivo_anulacion ? 'Motivo: ' . str_replace(' (Sin reintegro)', '', $t->motivo_anulacion) : null,
                ]);
            }
        }

        // ── Cuotas cobradas (o cobradas que luego fueron anuladas) ──
        $cuotasBaseQuery = \App\Models\Cuota::whereHas('transaccion', function($q) use ($socio) {
            $q->where('socio_id', $socio->id);
        });

        $socioCuotasIds = (clone $cuotasBaseQuery)->pluck('id');

        // Logs de anulación de cuotas individuales
        $logsAnulacionCuotas = \App\Models\AuditLog::where('accion', 'anular_cuota')
            ->where('modelo', 'Cuota')
            ->whereIn('modelo_id', $socioCuotasIds)
            ->get()
            ->keyBy('modelo_id');

        $cuotas = (clone $cuotasBaseQuery)
            ->where(function($q) use ($logsAnulacionCuotas) {
                $q->whereNotNull('cobrada_en')
                  ->orWhereIn('id', $logsAnulacionCuotas->keys());
            })
            ->with('transaccion.prestador', 'periodo')
            ->get();

        foreach ($cuotas as $c) {
            $logAnulacion = $logsAnulacionCuotas->get($c->id);
            
            // Determinar la fecha en que se cobró realmente (si se anuló individualmente, cobrada_en es null, 
            // pero lo tenemos en valores_antes del log)
            $fechaCobroOriginal = $c->cobrada_en;
            if (!$fechaCobroOriginal && $logAnulacion && isset($logAnulacion->valores_antes['cobrada_en'])) {
                $fechaCobroOriginal = \Carbon\Carbon::parse($logAnulacion->valores_antes['cobrada_en']);
            }

            // Movimiento de CARGO (cuando se cobró)
            if ($fechaCobroOriginal) {
                $movs->push([
                    'id'     => 'c_'.$c->id,
                    'tipo'   => 'cuota',
                    'titulo' => 'Cuota ' . $c->nro_cuota . ' - ' . ($c->transaccion->prestador->nombre ?? 'Negocio'),
                    'monto'  => $c->monto,
                    'signo'  => '-',
                    'estado' => $c->estado === 'anulada' ? 'anulada' : $c->estado,
                    'fecha'  => \Carbon\Carbon::parse($fechaCobroOriginal)->toIso8601String(),
                ]);
            }

            // Movimiento de REINTEGRO / ANULACIÓN (si fue anulada)
            if ($c->estado === 'anulada' || $logAnulacion) {
                $nombreNegocio = $c->transaccion->prestador->nombre ?? 'Negocio';
                
                $sinReintegro = false;
                $motivo = null;
                $fechaAnulacion = $c->updated_at->toIso8601String();

                // 1. ¿Fue anulada individualmente?
                if ($logAnulacion) {
                    $sinReintegro = !($logAnulacion->valores_despues['devolver_saldo'] ?? true);
                    $motivo = $logAnulacion->valores_despues['motivo_anulacion'] ?? null;
                    $fechaAnulacion = $logAnulacion->created_at->toIso8601String();
                } else {
                    // 2. ¿Fue anulada porque se anuló toda la venta?
                    if ($c->transaccion && $c->transaccion->estado === 'anulada') {
                        $sinReintegro = str_contains($c->transaccion->motivo_anulacion ?? '', '(Sin reintegro)');
                        $motivo = $c->transaccion->motivo_anulacion;
                    }
                }

                $movs->push([
                    'id'     => 'c_anul_'.$c->id,
                    'tipo'   => 'acreditacion',
                    'titulo' => $sinReintegro 
                                ? 'Anulación de cuota ' . $c->nro_cuota . ' sin reintegro (' . $nombreNegocio . ')'
                                : 'Reintegro cuota ' . $c->nro_cuota . ' (' . $nombreNegocio . ')',
                    'monto'  => $sinReintegro ? 0 : $c->monto,
                    'signo'  => $sinReintegro ? '' : '+',
                    'estado' => $sinReintegro ? 'aplicado' : 'devuelto',
                    'fecha'  => $fechaAnulacion,
                    'detalle' => $motivo ? 'Motivo: ' . str_replace(' (Sin reintegro)', '', $motivo) : null,
                ]);
            }
        }


        // ── Ajustes por edición de ventas (usando AuditLog) ──
        $transaccionIds = \App\Models\Transaccion::where('socio_id', $socio->id)->pluck('id');
        $ediciones = \App\Models\AuditLog::where('accion', 'edicion_transaccion')
            ->whereIn('modelo_id', $transaccionIds)
            ->get();

        foreach ($ediciones as $edit) {
            $montoAntes = (float)($edit->valores_antes['monto_total'] ?? 0);
            $montoAhora = (float)($edit->valores_despues['monto_total'] ?? 0);
            $diferencia = $montoAhora - $montoAntes;

            if (abs($diferencia) < 0.01) continue;

            $transaccion = \App\Models\Transaccion::with('prestador:id,nombre')->find($edit->modelo_id);
            $nombreNegocio = $transaccion?->prestador?->nombre ?? 'Negocio';

            $movs->push([
                'id'     => 'adj_'.$edit->id,
                'tipo'   => 'ajuste',
                'titulo' => $diferencia < 0
                    ? $nombreNegocio . ' te reintegró dinero'
                    : 'Cargo adicional de ' . $nombreNegocio,
                'monto'  => abs($diferencia),
                'signo'  => $diferencia < 0 ? '+' : '-',
                'estado' => 'aplicado',
                'fecha'  => $edit->created_at->toIso8601String(),
                'detalle' => $transaccion?->motivo_edicion ? 'Motivo: ' . $transaccion->motivo_edicion : null,
            ]);
        }

        // ── Préstamos otorgados ──
        foreach ($socio->prestamos as $p) {
            $movs->push([
                'id'     => 'p_'.$p->id,
                'tipo'   => 'prestamo',
                'titulo' => 'Préstamo otorgado',
                'monto'  => $p->monto_total,
                'signo'  => '+',
                'estado' => $p->estado,
                'fecha'  => $p->created_at->toIso8601String(),
            ]);
        }

        // ── Cuotas préstamo pagadas ──
        $cuotasP = \App\Models\CuotaPrestamo::whereHas('prestamo', function($q) use ($socio) {
            $q->where('socio_id', $socio->id);
        })->where('estado', 'pagada')->get();

        foreach ($cuotasP as $cp) {
            $movs->push([
                'id'     => 'cp_'.$cp->id,
                'tipo'   => 'cuota_prestamo',
                'titulo' => 'Pago cuota préstamo ' . $cp->nro_cuota,
                'monto'  => $cp->monto,
                'signo'  => '-',
                'estado' => 'pagada',
                'fecha'  => ($cp->pagada_en ? \Carbon\Carbon::parse($cp->pagada_en) : $cp->updated_at)->toIso8601String(),
            ]);
        }

        // ── Avisos de tope $100.000 post-depósito (24 hs) ──
        foreach ($socio->avisosTopePostDeposito() as $aviso) {
            $montoFmt = number_format($aviso['monto'], 0, ',', '.');
            $movs->push([
                'id'      => 'tope24_' . $aviso['prestador_id'] . '_' . $aviso['fecha'],
                'tipo'    => 'aviso_tope',
                'titulo'  => "{$aviso['prestador_nombre']} descontó \${$montoFmt} de una venta vieja",
                'monto'   => $aviso['monto'],
                'signo'   => '-',
                'estado'  => $aviso['bloqueado_activo'] ? 'Tope 24hs activo' : 'Aviso 24hs',
                'fecha'   => $aviso['fecha'],
                'detalle' => "Durante las próximas 24 hs (hasta el {$aviso['hasta_texto']} hs) no podés comprar ahí. Esto lo hacemos para evitar que se descuente todo el depósito como pasó en meses anteriores.",
            ]);
        }

        return $movs->sortByDesc('fecha')->values();
    }

    /**
     * Paginated movimientos (transacciones, cuotas, acreditaciones).
     */
    public function movimientos(Request $request)
    {
        $socio = $request->user()->socio;
        $movimientos = $this->getMovimientos($socio);

        $page = $request->get('page', 1);
        $perPage = 15;
        $total = $movimientos->count();
        $items = $movimientos->slice(($page - 1) * $perPage, $perPage)->values();

        return response()->json([
            'success' => true,
            'data'    => [
                'current_page' => (int)$page,
                'data' => $items,
                'last_page' => ceil($total / $perPage) ?: 1,
                'total' => $total,
            ]
        ]);
    }

    /**
     * Paginated acreditaciones with periodo.
     */
    public function acreditaciones(Request $request)
    {
        $socio = $request->user()->socio;

        $acreditaciones = $socio->acreditaciones()
            ->with('periodo:id,nombre')
            ->orderByDesc('created_at')
            ->paginate(15);

        return response()->json([
            'success' => true,
            'data'    => $acreditaciones,
        ]);
    }

    /**
     * Update password — the only write action available to socios.
     */
    public function updatePassword(Request $request)
    {
        $request->validate([
            'current_password' => 'required|string',
            'password'         => 'required|string|min:6|confirmed',
        ]);

        $user = $request->user();

        if (!Hash::check($request->current_password, $user->password)) {
            return response()->json([
                'success' => false,
                'message' => 'La contraseña actual es incorrecta.',
            ], 422);
        }

        $user->update(['password' => $request->password]);

        return response()->json([
            'success' => true,
            'data'    => ['message' => 'Contraseña actualizada correctamente.'],
        ]);
    }
}
