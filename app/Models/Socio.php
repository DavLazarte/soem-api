<?php

namespace App\Models;

use Illuminate\Database\Eloquent\Model;
use Illuminate\Database\Eloquent\SoftDeletes;

class Socio extends Model
{
    use SoftDeletes;

    protected $table = 'socios';

    protected $fillable = [
        'user_id',
        'legajo',
        'nombre',
        'apellido',
        'celular',
        'estado',
        'saldo_disponible',
        'deposito_automatico',
        'saldo_anterior',
    ];

    protected $casts = [
        'saldo_disponible'    => 'decimal:2',
        'saldo_anterior'      => 'decimal:2',
        'deposito_automatico' => 'boolean',
    ];

    // Relaciones
    public function user()
    {
        return $this->belongsTo(User::class);
    }

    public function acreditaciones()
    {
        return $this->hasMany(Acreditacion::class);
    }

    public function transacciones()
    {
        return $this->hasMany(Transaccion::class);
    }

    public function prestamos()
    {
        return $this->hasMany(Prestamo::class);
    }

    // Helpers
    public function nombreCompleto(): string
    {
        return "{$this->nombre} {$this->apellido}";
    }

    public function tieneSaldoDisponible(float $monto): bool
    {
        return $this->saldo_disponible >= $monto;
    }

    const TOPE_POST_DEPOSITO = 100000;
    const HORAS_POST_DEPOSITO = 24;

    public function cuotasPendientes()
    {
        return $this->transacciones()
            ->where('es_cuotas', true)
            ->whereHas('cuotas', fn($q) => $q->where('estado', 'pendiente'))
            ->with(['cuotas' => fn($q) => $q->where('estado', 'pendiente'), 'prestador'])
            ->get();
    }

    /**
     * Evalúa el tope de $100.000 por local dentro de las 24 hs posteriores a la última acreditación.
     */
    public function estadoTopePostDeposito(int $prestadorId): array
    {
        $tope = (float) self::TOPE_POST_DEPOSITO;
        $ultimaAcreditacion = $this->acreditaciones()
            ->where('estado', 'acreditado')
            ->orderByDesc('created_at')
            ->first();

        if (!$ultimaAcreditacion) {
            return [
                'en_ventana'       => false,
                'liberado_admin'   => false,
                'inhabilitado'     => false,
                'consumido'        => 0,
                'tope'             => $tope,
                'disponible_local' => $tope,
                'hasta'            => null,
                'hasta_texto'      => null,
            ];
        }

        $desde = $ultimaAcreditacion->created_at;
        $hasta = $desde->copy()->addHours(self::HORAS_POST_DEPOSITO);

        if ($hasta->isPast()) {
            return [
                'en_ventana'       => false,
                'liberado_admin'   => false,
                'inhabilitado'     => false,
                'consumido'        => 0,
                'tope'             => $tope,
                'disponible_local' => $tope,
                'hasta'            => $hasta->toIso8601String(),
                'hasta_texto'      => $hasta->format('d/m H:i'),
            ];
        }

        // Horario comercial permitido (08:00 a 22:00 hs): no se restringe por tope
        $horaActual = (int) now()->format('H');
        if ($horaActual >= 8 && $horaActual < 22) {
            return [
                'en_ventana'       => false,
                'liberado_admin'   => false,
                'inhabilitado'     => false,
                'consumido'        => 0,
                'tope'             => $tope,
                'disponible_local' => (float) $this->saldo_disponible,
                'hasta'            => $hasta->toIso8601String(),
                'hasta_texto'      => $hasta->format('d/m H:i'),
            ];
        }

        $liberado = AuditLog::where('accion', 'liberar_tope_24h')
            ->where('modelo', 'Socio')
            ->where('modelo_id', $this->id)
            ->where('created_at', '>=', $desde)
            ->exists();

        $ventasDirectas = $this->transacciones()
            ->where('prestador_id', $prestadorId)
            ->where('estado', 'confirmada')
            ->where('es_cuotas', false)
            ->where('created_at', '>=', $desde)
            ->where('created_at', '<=', $hasta)
            ->sum('monto_total');

        $cuotasCobradas = Cuota::where('estado', 'cobrada')
            ->where('cobrada_en', '>=', $desde)
            ->where('cobrada_en', '<=', $hasta)
            ->whereHas('transaccion', function ($q) use ($prestadorId) {
                $q->where('socio_id', $this->id)
                  ->where('prestador_id', $prestadorId)
                  ->where('estado', 'confirmada');
            })
            ->sum('monto');

        $consumido = round((float) $ventasDirectas + (float) $cuotasCobradas, 2);
        $disponible = max(0, round($tope - $consumido, 2));
        $inhabilitado = !$liberado && ($consumido >= $tope);

        return [
            'en_ventana'       => true,
            'liberado_admin'   => $liberado,
            'inhabilitado'     => $inhabilitado,
            'consumido'        => $consumido,
            'tope'             => $tope,
            'disponible_local' => $liberado ? (float) $this->saldo_disponible : $disponible,
            'desde'            => $desde->toIso8601String(),
            'hasta'            => $hasta->toIso8601String(),
            'hasta_texto'      => $hasta->format('d/m H:i'),
        ];
    }

    /**
     * Devuelve los locales que alcanzaron el tope de $100.000 en las 24 hs posteriores al último depósito.
     */
    public function avisosTopePostDeposito(): array
    {
        $tope = (float) self::TOPE_POST_DEPOSITO;
        $ultimaAcreditacion = $this->acreditaciones()
            ->where('estado', 'acreditado')
            ->orderByDesc('created_at')
            ->first();

        if (!$ultimaAcreditacion) {
            return [];
        }

        $desde = $ultimaAcreditacion->created_at;
        $hasta = $desde->copy()->addHours(self::HORAS_POST_DEPOSITO);

        // Si ya pasaron las 24 hs o estamos en horario comercial (08:00 a 22:00), no mostrar avisos de bloqueo
        $horaActual = (int) now()->format('H');
        if ($hasta->isPast() || ($horaActual >= 8 && $horaActual < 22)) {
            return [];
        }

        $enVentana = $hasta->isFuture();

        $liberado = AuditLog::where('accion', 'liberar_tope_24h')
            ->where('modelo', 'Socio')
            ->where('modelo_id', $this->id)
            ->where('created_at', '>=', $desde)
            ->exists();

        $porPrestador = [];

        // Ventas directas en las 24hs post-depósito (SOLO las realizadas fuera de horario comercial: 22:00 a 08:00)
        $txs = $this->transacciones()
            ->where('estado', 'confirmada')
            ->where('es_cuotas', false)
            ->where('created_at', '>=', $desde)
            ->where('created_at', '<=', $hasta)
            ->whereRaw('(HOUR(created_at) < 8 OR HOUR(created_at) >= 22)')
            ->with('prestador:id,nombre')
            ->get();

        foreach ($txs as $t) {
            $pid = $t->prestador_id;
            if (!isset($porPrestador[$pid])) {
                $porPrestador[$pid] = [
                    'prestador_id'     => $pid,
                    'prestador_nombre' => $t->prestador->nombre ?? 'Negocio',
                    'monto'            => 0,
                    'ultima_fecha'     => $t->created_at,
                ];
            }
            $porPrestador[$pid]['monto'] += (float) $t->monto_total;
            if ($t->created_at > $porPrestador[$pid]['ultima_fecha']) {
                $porPrestador[$pid]['ultima_fecha'] = $t->created_at;
            }
        }

        // Cuotas cobradas en las 24hs post-depósito (SOLO las cobradas fuera de horario comercial: 22:00 a 08:00)
        $cuotas = Cuota::where('estado', 'cobrada')
            ->where('cobrada_en', '>=', $desde)
            ->where('cobrada_en', '<=', $hasta)
            ->whereRaw('(HOUR(cobrada_en) < 8 OR HOUR(cobrada_en) >= 22)')
            ->whereHas('transaccion', function ($q) {
                $q->where('socio_id', $this->id)
                  ->where('estado', 'confirmada');
            })
            ->with('transaccion.prestador:id,nombre')
            ->get();

        foreach ($cuotas as $c) {
            $pid = $c->transaccion->prestador_id;
            $fechaCobro = \Carbon\Carbon::parse($c->cobrada_en);
            if (!isset($porPrestador[$pid])) {
                $porPrestador[$pid] = [
                    'prestador_id'     => $pid,
                    'prestador_nombre' => $c->transaccion->prestador->nombre ?? 'Negocio',
                    'monto'            => 0,
                    'ultima_fecha'     => $fechaCobro,
                ];
            }
            $porPrestador[$pid]['monto'] += (float) $c->monto;
            if ($fechaCobro > $porPrestador[$pid]['ultima_fecha']) {
                $porPrestador[$pid]['ultima_fecha'] = $fechaCobro;
            }
        }

        $avisos = [];
        foreach ($porPrestador as $item) {
            if ($item['monto'] >= $tope) {
                $avisos[] = [
                    'prestador_id'     => $item['prestador_id'],
                    'prestador_nombre' => $item['prestador_nombre'],
                    'monto'            => round($item['monto'], 2),
                    'fecha'            => $item['ultima_fecha']->toIso8601String(),
                    'hasta'            => $hasta->toIso8601String(),
                    'hasta_texto'      => $hasta->format('d/m H:i'),
                    'bloqueado_activo' => $enVentana && !$liberado,
                    'liberado_admin'   => $liberado,
                ];
            }
        }

        return $avisos;
    }
}