<?php

namespace App\Console\Commands;

use App\Models\CuotaPrestamo;
use App\Models\Periodo;
use App\Models\Prestamo;
use App\Models\Socio;
use App\Models\User;
use Illuminate\Console\Command;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Facades\Log;

class ImportPrestamosTxt extends Command
{
    protected $signature = 'soem:import-prestamos';
    protected $description = 'Importa prestamos historicos desde prestamos.txt ubicado en la misma carpeta';

    public function handle()
    {
        // Busca prestamos.txt exactamente en la misma carpeta que este comando (app/Console/Commands/)
        $filepath = __DIR__ . '/prestamos.txt';

        if (!file_exists($filepath)) {
            $this->error("No se encontró el archivo prestamos.txt en la carpeta Commands.");
            $this->error("Ruta buscada: " . $filepath);
            return;
        }

        $this->info("Leyendo archivo: {$filepath}...");
        $content = file_get_contents($filepath);
        $lines = explode("\n", str_replace("\r", "", trim($content)));

        if (count($lines) < 2) {
            $this->error("El archivo está vacío o no tiene registros.");
            return;
        }

        // Remover cabeceras
        array_shift($lines);

        $total = count($lines);
        $this->info("Se encontraron {$total} registros para importar.");

        $bar = $this->output->createProgressBar($total);
        $bar->start();

        $creados = 0;
        $omitidos = [];
        $errores = [];

        // Buscar el primer superadmin disponible para asignar como aprobador
        $admin = User::where('role', 'superadmin')->first() ?? User::where('role', 'admin')->first();
        if (!$admin) {
            $this->error("No se encontró ningún usuario administrador para asignar como aprobador.");
            return;
        }
        $adminId = $admin->id;

        DB::beginTransaction();
        try {
            foreach ($lines as $line) {
                if (empty(trim($line))) continue;

                $cols = explode("\t", $line);
                if (count($cols) < 5) {
                    $cols = preg_split('/\s{2,}/', $line); // Intenta separar por 2+ espacios si no hay tabs
                    if (count($cols) < 5) {
                        $errores[] = ['linea' => $line, 'motivo' => 'Menos de 5 columnas'];
                        $bar->advance();
                        continue;
                    }
                }

                $totalCols = count($cols);
                $cuotaActualStr = trim($cols[$totalCols - 1]);
                $montoCuota     = floatval(trim($cols[$totalCols - 2]));
                $montoTotal     = floatval(trim($cols[$totalCols - 3]));
                $legajo         = trim($cols[0]);

                // Ej: "1/3"
                $parts = explode('/', $cuotaActualStr);
                if (count($parts) !== 2) {
                    $errores[] = ['linea' => $line, 'motivo' => "Formato cuota '$cuotaActualStr' inválido"];
                    $bar->advance();
                    continue;
                }

                $cuotaActual = (int) $parts[0];
                $totalCuotas = (int) $parts[1];

                $socio = Socio::where('legajo', $legajo)->first();
                if (!$socio) {
                    $omitidos[] = ['legajo' => $legajo, 'linea' => $line];
                    $bar->advance();
                    continue;
                }

                $estadoPrestamo = ($cuotaActual >= $totalCuotas) ? 'finalizado' : 'vigente';

                $prestamo = Prestamo::create([
                    'socio_id'        => $socio->id,
                    'monto_total'     => $montoTotal,
                    'cantidad_cuotas' => $totalCuotas,
                    'monto_cuota'     => $montoCuota,
                    'cuotas_pagadas'  => $cuotaActual,
                    'estado'          => $estadoPrestamo,
                    'aprobado_por'    => $adminId,
                    'observaciones'   => 'Importación masiva.',
                ]);

                // Crear las cuotas
                for ($i = 1; $i <= $totalCuotas; $i++) {
                    $mesOffset = $i - $cuotaActual; 
                    
                    // La cuotaActual corresponde al mes de Junio 2026 (mes 6)
                    $fechaCuota = now()->setYear(2026)->setMonth(6)->setDay(1)->addMonths($mesOffset);
                    $mes = $fechaCuota->month;
                    $anio = $fechaCuota->year;

                    $periodo = Periodo::firstOrCreate(
                        ['mes' => $mes, 'anio' => $anio],
                        [
                            'nombre' => ucfirst($fechaCuota->translatedFormat('F Y')),
                            'estado' => 'abierto',
                        ]
                    );

                    $estadoCuota = ($i <= $cuotaActual) ? 'pagada' : 'pendiente';
                    $pagadaEn = ($estadoCuota === 'pagada') ? now() : null;

                    CuotaPrestamo::create([
                        'prestamo_id' => $prestamo->id,
                        'nro_cuota'   => $i,
                        'monto'       => $montoCuota,
                        'estado'      => $estadoCuota,
                        'periodo_id'  => $periodo->id,
                        'pagada_en'   => $pagadaEn,
                    ]);
                }

                $creados++;
                $bar->advance();
            }

            DB::commit();
            $bar->finish();
            $this->newLine(2);
            $this->info("¡Importación finalizada con éxito!");
            $this->line("Préstamos importados: <fg=green>{$creados}</>");
            
            $cantOmitidos = count($omitidos);
            $cantErrores = count($errores);
            
            $this->line("Omitidos (Socio no encontrado): <fg=yellow>{$cantOmitidos}</>");
            if ($cantOmitidos > 0) {
                $this->table(['Legajo', 'Línea Original'], $omitidos);
            }

            $this->line("Errores de formato: <fg=red>{$cantErrores}</>");
            if ($cantErrores > 0) {
                $this->table(['Línea Original', 'Motivo'], $errores);
            }

        } catch (\Exception $e) {
            DB::rollBack();
            $bar->finish();
            $this->newLine(2);
            $this->error("Ocurrió un error en la importación. Se deshicieron los cambios.");
            $this->error($e->getMessage());
            Log::error('Error importando prestamos masivos: ' . $e->getMessage());
        }
    }
}
