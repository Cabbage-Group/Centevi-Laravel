<?php

namespace App\Http\Controllers\API\ordenes;

use App\Http\Controllers\Controller;
use App\Models\Ordenes;
use App\Models\Anticipo;
use Illuminate\Http\Request;
use Illuminate\Support\Facades\Validator;
use App\Models\TiposFasesOrdenes;
use App\Models\FasesOrdenes;
use App\Models\ContactoOrden;
use App\Models\Cristales;
use App\Models\NroOrden;
use Illuminate\Support\Facades\DB;
use Barryvdh\DomPDF\Facade\Pdf;
use Carbon\Carbon;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Cache;
use App\Models\CorrecionesOrdenes;
use App\Models\FasesCorreccionesOrdenes;
use App\Models\Pedido;
use App\Models\ProveedorMaterial;
use App\Services\InterfuerzaService;
use App\Services\AnticiposSyncService;
use League\Uri\Http;

class OrdenesApiController extends Controller
{

  protected $interfuerza;



  public function __construct(InterfuerzaService $interfuerza)
  {
    $this->interfuerza = $interfuerza;
  }

  public function obtenerOrdenes(Request $request)
  {
    $search             = $request->input('search', '');
    $limit              = $request->input('limit', 20);
    $page               = $request->input('page', 1);
    $sortColumn         = $request->input('sortColumn', 'id_orden');
    $sortOrder          = $request->input('sortOrder', 'asc');
    $lenteContacto      = $request->input('lenteContacto', []); // ahora recibe strings: 'aro' | 'contacto' | 'onefit' | 'onefitmed'
    $estados            = $request->input('estados', []);
    $pagado             = $request->input('pagado', []);
    $sucursal           = $request->input('sucursal', []);
    $laboratorio        = $request->input('laboratorio', []);
    $fase               = $request->input('fase', []);
    $proveedor          = $request->input('proveedor', []);
    $serviciosFiltrados = $request->input('serviciosFiltrados', []);
    $fecha              = $request->input('fecha', '');
    $cancelada          = $request->input('cancelada', null);

    $TIPOS_LENTE_VALIDOS = ['aro', 'contacto', 'onefit', 'onefitmed'];

    $validColumns = ['id_orden', 'nro_orden_id', 'created_at', 'paciente', 'sucursal'];
    if (!in_array($sortColumn, $validColumns)) {
      $sortColumn = 'id_orden';
    }
    $sortOrder = $sortOrder === 'desc' ? 'desc' : 'asc';

    $query = Ordenes::with([
      'paciente:id_paciente,nro_cedula,nombres,celular,apellidos',
      'sucursal:id_sucursal,nombre,ubicacion,ubicacion_maps',
      'fasesOrdenes.tipoFaseOrden',
      'fasesOrdenes.usuario',
      'correciones.faseCorreccionOrden.tipoFaseCorreccionOrden',
      'correciones.faseCorreccionOrden.usuario',
    ]);

    if (!empty($search)) {
      $query->where(function ($q) use ($search) {
        $q->where('id_orden', 'like', "%$search%")
          ->orWhere('nro_orden_id', 'like', "%$search%")
          ->orWhere('nro_factura', 'like', "%$search%")
          ->orWhere('created_at', 'like', "%$search%")
          ->orWhereHas('paciente', function ($q) use ($search) {
            $searchTerms = explode(' ', trim($search));
            $q->where(function ($innerQ) use ($searchTerms) {
              foreach ($searchTerms as $term) {
                if (!empty($term)) {
                  $innerQ->where(function ($nameQ) use ($term) {
                    $nameQ->where('nombres', 'like', "%$term%")
                      ->orWhere('apellidos', 'like', "%$term%");
                  });
                }
              }
            })
              ->orWhere('celular', 'like', "%$search%")
              ->orWhere('nro_cedula', 'like', "%$search%");
          })
          ->orWhereHas('sucursal', function ($q) use ($search) {
            $q->where('nombre', 'like', "%$search%");
          })
          ->orWhereHas('fasesOrdenes', function ($q) use ($search) {
            $q->where('laboratorio', 'like', "%$search%");
          });
      });
    }

    if (!empty($fecha)) {
      $fechas = explode(' - ', $fecha);
      if (count($fechas) === 2) {
        $fechaInicio = trim($fechas[0]);
        $fechaFin    = trim($fechas[1]);
        if (strtotime($fechaInicio) && strtotime($fechaFin)) {
          $query->whereBetween('created_at', [
            $fechaInicio . ' 00:00:00',
            $fechaFin . ' 23:59:59',
          ]);
        }
      }
    }

    if (!empty($lenteContacto)) {
      $tiposSeleccionados = array_values(array_intersect((array) $lenteContacto, $TIPOS_LENTE_VALIDOS));

      if (!empty($tiposSeleccionados)) {
        $query->where(function ($q) use ($tiposSeleccionados) {
          foreach ($tiposSeleccionados as $tipo) {
            $q->orWhere(function ($qq) use ($tipo) {
              switch ($tipo) {
                case 'onefitmed':
                  $qq->where('lente_escleral_onefit_med', 1);
                  break;
                case 'onefit':
                  $qq->where('lente_escleral_onefit', 1)
                    ->where('lente_escleral_onefit_med', 0);
                  break;
                case 'contacto':
                  $qq->where('lente_contacto', 1)
                    ->where('lente_escleral_onefit', 0)
                    ->where('lente_escleral_onefit_med', 0);
                  break;
                default: // aro
                  $qq->where('lente_contacto', 0)
                    ->where('lente_escleral_onefit', 0)
                    ->where('lente_escleral_onefit_med', 0);
                  break;
              }
            });
          }
        });
      }
    }

    if (!empty($pagado)) {
      $query->whereIn('pagado', (array) $pagado);
    }

    if (!empty($sucursal)) {
      $query->whereIn('id_sucursal', (array) $sucursal);
    }

    if (!empty($laboratorio)) {
      $query->whereHas('fasesOrdenes', function ($q) use ($laboratorio) {
        $q->whereIn('laboratorio', (array) $laboratorio);
      });
    }

    if (!empty($proveedor)) {
      $query->whereHas('fasesOrdenes', function ($q) use ($proveedor) {
        $q->whereIn('proveedor_material', (array) $proveedor);
      });
    }

    if (!empty($serviciosFiltrados)) {
      $query->where(function ($q) use ($serviciosFiltrados) {
        $q->whereIn('tipo_cristal_od', (array) $serviciosFiltrados)
          ->orWhereIn('tipo_cristal_oi', (array) $serviciosFiltrados);
      });
    }

    if ($cancelada == true) {
      $query->where('cancelada', $cancelada);
    }

    $tiposFases = TiposFasesOrdenes::pluck('tipo_fase_orden', 'id');

    $hayFiltrosCalculados = !empty($fase) || !empty($estados);

    // Helper reutilizable para derivar el tipo de lente a partir de las 3 columnas booleanas
    $resolverTipoLente = function ($orden) {
      if ($orden->lente_escleral_onefit_med) {
        return 'onefitmed';
      }
      if ($orden->lente_escleral_onefit) {
        return 'onefit';
      }
      if ($orden->lente_contacto) {
        return 'contacto';
      }
      return 'aro';
    };

    // Calcula [estado, siguienteFase] de una orden a partir de sus fases.
    // Se usa tanto en la pasada liviana de filtros como al construir las filas.
    $calcularEstadoOrden = function ($fases) use ($tiposFases) {
      $ultimaFase    = $fases->sortByDesc('tipo_fase_orden_id')->first();
      $estado        = 'Sin estado';
      $siguienteFase = 'Nuevo';

      // Mismo criterio que status_primera_fase en obtenerOrdenPaciente:
      // se toma la primera fase tipo 2 (MIN(id)) y DATEDIFF por días calendario.
      // Si aún no existe el registro de Enviado, se toma la fase Nuevo completada.
      $primeraFaseTipo2 = $fases->where('tipo_fase_orden_id', 2)->sortBy('id')->first()
        ?? $fases->where('tipo_fase_orden_id', 1)->where('status', 1)->sortBy('id')->first();

      // En fase Retirado (existe registro tipo 5) la orden siempre está completada,
      // aunque le falten registros de fases intermedias.
      if ($fases->contains(fn($f) => $f->tipo_fase_orden_id == 5)) {
        $estado = 'Completado';
      } elseif ($primeraFaseTipo2 && !empty($primeraFaseTipo2->fecha_fase)) {
        $fechaFase      = Carbon::parse(Carbon::parse($primeraFaseTipo2->fecha_fase)->format('Y-m-d'), 'UTC');
        $hoy            = Carbon::parse(today()->format('Y-m-d'), 'UTC');
        $diasDiferencia = (int) round($fechaFase->diffInDays($hoy, false));

        if ($diasDiferencia <= 6) {
          $estado = 'OK';
        } elseif ($diasDiferencia == 7) {
          $estado = 'Advertencia';
        } else {
          $estado = 'Crítico';
        }
      }

      if ($ultimaFase) {
        if ($ultimaFase->tipo_fase_orden_id == 5) {
          $siguienteFase = 'Retirado';
        } elseif ($ultimaFase->tipo_fase_orden_id == 4) {
          $siguienteFase = 'Listo';
        } elseif ($ultimaFase->tipo_fase_orden_id == 1 && $ultimaFase->status == 0) {
          $siguienteFase = 'Nuevo';
        } else {
          $nuevoTipoFase = ($ultimaFase->status == 1 && $ultimaFase->tipo_fase_orden_id < 4)
            ? $ultimaFase->tipo_fase_orden_id + 1
            : $ultimaFase->tipo_fase_orden_id;

          $siguienteFase = $tiposFases[$nuevoTipoFase] ?? 'Finalizado';
        }
      }

      return [$estado, $siguienteFase];
    };

    // Calcula [estado, siguienteFase] de una corrección a partir de sus fases.
    $calcularEstadoCorreccion = function ($fases) use ($tiposFases) {
      $ultimaFaseCorr    = $fases->sortByDesc('tipo_fase_correccion_orden_id')->first();
      $estadoCorr        = 'Sin estado';
      $siguienteFaseCorr = 'Nuevo';

      if ($ultimaFaseCorr) {
        $diasC = now()->diffInDays($ultimaFaseCorr->fecha_fase);

        if ($ultimaFaseCorr->tipo_fase_correccion_orden_id == 5) {
          $estadoCorr = 'Completado';
        } elseif ($diasC <= 6) {
          $estadoCorr = 'OK';
        } elseif ($diasC == 7) {
          $estadoCorr = 'Advertencia';
        } elseif ($diasC >= 8) {
          $estadoCorr = 'Crítico';
        }

        if ($ultimaFaseCorr->tipo_fase_correccion_orden_id == 5) {
          $siguienteFaseCorr = 'Retirado';
        } elseif ($ultimaFaseCorr->tipo_fase_correccion_orden_id == 4) {
          $siguienteFaseCorr = 'Listo';
        } elseif ($ultimaFaseCorr->tipo_fase_correccion_orden_id == 1 && $ultimaFaseCorr->status == 0) {
          $siguienteFaseCorr = 'Nuevo';
        } else {
          $nuevoTipoFaseC = ($ultimaFaseCorr->status == 1 && $ultimaFaseCorr->tipo_fase_correccion_orden_id < 4)
            ? $ultimaFaseCorr->tipo_fase_correccion_orden_id + 1
            : $ultimaFaseCorr->tipo_fase_correccion_orden_id;

          $siguienteFaseCorr = $tiposFases[$nuevoTipoFaseC] ?? 'Finalizado';
        }
      }

      return [$ultimaFaseCorr, $estadoCorr, $siguienteFaseCorr];
    };

    $buildFilas = function ($orden) use ($resolverTipoLente, $calcularEstadoOrden, $calcularEstadoCorreccion) {
      $ultimaFase = $orden->fasesOrdenes->sortByDesc('tipo_fase_orden_id')->first();
      [$estado, $siguienteFase] = $calcularEstadoOrden($orden->fasesOrdenes);

      $filas = [[
        'id_orden'           => $orden->id_orden,
        'nro_orden_id'       => $orden->nro_orden_id,
        'nro_factura'        => $orden->nro_factura,
        'pagado'             => $orden->pagado,
        'es_correccion'      => false,
        'created_at'         => $orden->created_at ? Carbon::parse($orden->created_at)->format('d-m-Y') : null,
        'laboratorio'        => $orden->fasesOrdenes->whereNotNull('laboratorio')->pluck('laboratorio')->first() ?? null,
        'proveedor_material' => $orden->fasesOrdenes->whereNotNull('proveedor_material')->pluck('proveedor_material')->first() ?? null,
        'tipo_fase_orden'    => $siguienteFase,
        'elaborado_por_fase' => $ultimaFase->usuario->nombre ?? null,
        'siguiente_fase'     => $siguienteFase,
        'codigo_cristal'     => $orden->codigo_cristal,
        'id_paciente'        => $orden->paciente->id_paciente,
        'nro_cedula'         => $orden->paciente->nro_cedula,
        'nombres'            => $orden->paciente->nombres,
        'apellidos'          => $orden->paciente->apellidos,
        'celular'            => $orden->paciente->celular,
        'sucursal'           => $orden->sucursal->nombre,
        'lente_contacto'     => $orden->lente_contacto,
        'tipo_lente'         => $resolverTipoLente($orden),
        'correcciones'       => $orden->correciones->count(),
        'cancelada'          => $orden->cancelada ?? 0,
        'estado'             => $estado,
        'esfera_od'          => $orden['esfera_od'],
        'cilindro_od'        => $orden['cilindro_od'],
        'eje_od'             => $orden['eje_od'],
        'add_od'             => $orden['add_od'],
        'prisma_od'          => $orden['prisma_od'],
        'distancia_od'       => $orden['distancia_od'],
        'altura_od'          => $orden['altura_od'],
        'esfera_oi'          => $orden['esfera_oi'],
        'cilindro_oi'        => $orden['cilindro_oi'],
        'eje_oi'             => $orden['eje_oi'],
        'add_oi'             => $orden['add_oi'],
        'prisma_oi'          => $orden['prisma_oi'],
        'distancia_oi'       => $orden['distancia_oi'],
        'altura_oi'          => $orden['altura_oi'],
        'material_od'        => $orden['material_od'],
        'material_oi'        => $orden['material_oi'],
        'tipo_cristal_od'    => $orden['tipo_cristal_od'],
        'tipo_cristal_oi'    => $orden['tipo_cristal_oi'],
        'l_uno'              => $orden['l_uno'] ?? '-',
        'l_dos'              => $orden['l_dos'] ?? '-',
        'l_tres'             => $orden['l_tres'] ?? '-',
        'l_cuatro'           => $orden['l_cuatro'] ?? '-',
        'l_cinco'            => $orden['l_cinco'] ?? '-',
        'color'              => $orden['color'] ?? '_',
        'codigo'             => $orden['codigo'] ?? '_',
        'marca'              => $orden['marca'] ?? '_',
        'tipo_aro'           => $orden['tipo_aro'] ?? '_',
        'observaciones'      => $orden['observaciones'] ?? '_',
        'aro_centevi'        => $orden['aro_centevi'],
        'aro_propio'         => $orden['aro_propio'],
        'tratamientos_oi'    => $orden['tratamientos_oi'],
        'tratamientos_od'    => $orden['tratamientos_od'],
      ]];

      foreach ($orden->correciones as $index => $correccion) {
        $numero = $index + 1;

        [$ultimaFaseCorr, $estadoCorr, $siguienteFaseCorr] = $calcularEstadoCorreccion($correccion->faseCorreccionOrden);

        $filas[] = [
          'id_orden'           => "c-{$correccion->id}-{$orden->id_orden}",
          'id_real'            => $correccion->id,
          'id_orden_padre'     => $orden->id_orden,
          'es_correccion'      => true,
          'nro_orden_id'       => $orden->nro_orden_id . '-C' . $numero,
          'nro_factura'        => $orden->nro_factura,
          'pagado'             => $orden->pagado,
          'created_at'         => $correccion->created_at ? Carbon::parse($correccion->created_at)->format('d-m-Y') : null,
          'id_paciente'        => $orden->paciente->id_paciente,
          'nro_cedula'         => $orden->paciente->nro_cedula,
          'nombres'            => $orden->paciente->nombres,
          'apellidos'          => $orden->paciente->apellidos,
          'celular'            => $orden->paciente->celular,
          'sucursal'           => $orden->sucursal->nombre,
          'cancelada'          => $orden->cancelada ?? 0,
          'estado'             => $estadoCorr,
          'tipo_fase_orden'    => $siguienteFaseCorr,
          'fase_actual'        => $siguienteFaseCorr,
          'siguiente_fase'     => $siguienteFaseCorr,
          'lente_contacto'     => $orden->lente_contacto,
          'tipo_lente'         => $resolverTipoLente($orden),
          'correcciones'       => 0,
          'esfera_od'          => $correccion->esfera_od,
          'cilindro_od'        => $correccion->cilindro_od,
          'eje_od'             => $correccion->eje_od,
          'add_od'             => $correccion->add_od,
          'prisma_od'          => $correccion->prisma_od,
          'esfera_oi'          => $correccion->esfera_oi,
          'cilindro_oi'        => $correccion->cilindro_oi,
          'eje_oi'             => $correccion->eje_oi,
          'add_oi'             => $correccion->add_oi,
          'prisma_oi'          => $correccion->prisma_oi,
          'tipo_cristal_od'    => $correccion->tipo_cristal_od,
          'tipo_cristal_oi'    => $correccion->tipo_cristal_oi,
          'material_od'        => $correccion->material_od,
          'material_oi'        => $correccion->material_oi,
          'tratamientos_od'    => $correccion->tratamientos_od,
          'tratamientos_oi'    => $correccion->tratamientos_oi,
          'laboratorio'        => $correccion->faseCorreccionOrden ? $correccion->faseCorreccionOrden->whereNotNull('laboratorio')->pluck('laboratorio')->first() : null,
          'proveedor_material' => $correccion->faseCorreccionOrden ? $correccion->faseCorreccionOrden->whereNotNull('proveedor_material')->pluck('proveedor_material')->first() : null,
          'distancia_od'       => null,
          'altura_od'          => null,
          'distancia_oi'       => null,
          'altura_oi'          => null,
          'codigo_cristal'     => $correccion->codigo_cristal,
          'l_uno'              => '-',
          'l_dos'              => '-',
          'l_tres'             => '-',
          'l_cuatro'           => '-',
          'l_cinco'            => '-',
          'color'              => '_',
          'codigo'             => '_',
          'marca'              => '_',
          'tipo_aro'           => '_',
          'observaciones'      => $correccion->observacion_pedido ?? '_',
          'aro_centevi'        => null,
          'aro_propio'         => null,
        ];
      }

      return $filas;
    };

    if (!$hayFiltrosCalculados) {
      $ordenesPaginadas = $query->orderBy($sortColumn, $sortOrder)
        ->paginate($limit, ['*'], 'page', $page);

      $data = $ordenesPaginadas->getCollection()->flatMap($buildFilas);

      return response()->json([
        'data' => $data->values(),
        'meta' => [
          'total'         => $ordenesPaginadas->total(),
          'limit'         => $limit,
          'page'          => $page,
          'last_page'     => $ordenesPaginadas->lastPage(),
          'sortColumn'    => $sortColumn,
          'sortOrder'     => $sortOrder,
          'search'        => $search,
          'lenteContacto' => $lenteContacto,
          'estados'       => $estados,
        ],
      ]);
    }

    // Pasada liviana: solo se cargan las columnas necesarias para calcular estado/fase
    // de cada fila (orden y correcciones). El detalle completo se carga solo para la página actual.
    $filasLivianas = (clone $query)
      ->setEagerLoads([])
      ->select('ordenes.id_orden')
      ->with([
        'fasesOrdenes:id,ordenes_id,tipo_fase_orden_id,status,fecha_fase',
        'correciones:id,ordenes_id',
        'correciones.faseCorreccionOrden:id,correccion_ordenes_id,tipo_fase_correccion_orden_id,status,fecha_fase',
      ])
      ->orderBy($sortColumn, $sortOrder)
      ->get()
      ->flatMap(function ($orden) use ($calcularEstadoOrden, $calcularEstadoCorreccion) {
        [$estado, $siguienteFase] = $calcularEstadoOrden($orden->fasesOrdenes);
        $filas = [[
          'key'             => (string) $orden->id_orden,
          'id_orden'        => $orden->id_orden,
          'es_correccion'   => false,
          'estado'          => $estado,
          'tipo_fase_orden' => $siguienteFase,
        ]];

        foreach ($orden->correciones as $correccion) {
          [, $estadoCorr, $siguienteFaseCorr] = $calcularEstadoCorreccion($correccion->faseCorreccionOrden);
          $filas[] = [
            'key'             => "c-{$correccion->id}-{$orden->id_orden}",
            'id_orden'        => $orden->id_orden,
            'es_correccion'   => true,
            'estado'          => $estadoCorr,
            'tipo_fase_orden' => $siguienteFaseCorr,
          ];
        }

        return $filas;
      });

    if (!empty($fase)) {
      $filasLivianas = $filasLivianas->whereIn('tipo_fase_orden', (array) $fase)->values();
    }

    if (!empty($estados)) {
      $filasLivianas = $filasLivianas->whereIn('estado', (array) $estados)->values();
    }

    $totalFilas = $filasLivianas->count();
    // El card "Órdenes" cuenta solo órdenes (sin filas de corrección), igual que sin filtros
    $total      = $filasLivianas->where('es_correccion', false)->count();
    $filasPagina = $filasLivianas->slice(($page - 1) * $limit, $limit)->values();

    // Carga completa solo de las órdenes que aparecen en la página
    $filasCompletas = $query
      ->whereIn('id_orden', $filasPagina->pluck('id_orden')->unique()->values())
      ->get()
      ->flatMap($buildFilas)
      ->keyBy(fn($fila) => (string) $fila['id_orden']);

    $ordenesPaginadas = $filasPagina
      ->map(fn($fila) => $filasCompletas->get($fila['key']))
      ->filter()
      ->values();

    return response()->json([
      'data' => $ordenesPaginadas,
      'meta' => [
        'total'         => $total,
        'total_filas'   => $totalFilas,
        'limit'         => $limit,
        'page'          => $page,
        'last_page'     => ceil($totalFilas / $limit),
        'sortColumn'    => $sortColumn,
        'sortOrder'     => $sortOrder,
        'search'        => $search,
        'lenteContacto' => $lenteContacto,
        'estados'       => $estados,
      ],
    ]);
  }

  public function ordenes(Request $request)
  {
    $limit = $request->input('limit', 10);
    $page = $request->input('page', 1);
    $sortColumn = $request->input('sortColumn', 'created_at');
    $sortOrder = $request->input('sortOrder', 'asc');
    $search = $request->input('search', '');
    $lenteContacto = $request->input('lenteContacto', []);
    $status = $request->input('status', []);
    $pagado = $request->input('pagado', []);
    $sucursal = $request->input('sucursal', []);
    $fecha = $request->input('fecha', '');
    $laboratorio = $request->input('laboratorio', []);
    $fase = $request->input('fase', []);

    $validSortColumns = ['id_orden', 'created_at', 'nro_order_id'];
    if (!in_array($sortColumn, $validSortColumns)) {
      $sortColumn = 'id_orden';
    }

    $contadorFasesQuery = DB::table('fases_ordenes')
      ->select(
        'ordenes_id',
        DB::raw('COUNT(*) as total_fases'),
        DB::raw('SUM(1) as fases_completadas')
      )
      ->groupBy('ordenes_id');

    $primeraFaseQuery = DB::table('fases_ordenes as fo')
      ->join('tipos_fases_ordenes as tfo', 'fo.tipo_fase_orden_id', '=', 'tfo.id')
      ->leftJoinSub($contadorFasesQuery, 'contador_fases', 'fo.ordenes_id', '=', 'contador_fases.ordenes_id')
      ->leftJoin('fases_ordenes as fase4', function ($join) {
        $join->on('fo.ordenes_id', '=', 'fase4.ordenes_id')
          ->where('fase4.tipo_fase_orden_id', 4)
          ->where('fase4.status', 1);
      })
      ->select(
        'fo.ordenes_id',
        'fo.laboratorio as laboratorio_primera_fase',
        'fo.observacion as observacion_primera_fase',
        'fo.fecha_fase as fecha_primera_fase',
        'contador_fases.total_fases',
        'contador_fases.fases_completadas',
        DB::raw('DATEDIFF(CURRENT_DATE, fo.fecha_fase) as dias_transcurridos'),
        DB::raw("CASE
        WHEN contador_fases.total_fases = 4
            AND contador_fases.fases_completadas = 4
            AND fase4.ordenes_id IS NOT NULL THEN 'Completado'
        WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) <= 6 THEN 'Ok'
        WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) = 7 THEN 'Advertencia'
        WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) >= 8 THEN 'Critico'
        ELSE 'sin_status'
    END as status_primera_fase")
      )
      ->whereRaw('fo.id = (
            SELECT MIN(id)
            FROM fases_ordenes
            WHERE ordenes_id = fo.ordenes_id
            AND tipo_fase_orden_id = 1
        )');

    $ultimaFaseQuery = DB::table('fases_ordenes as fo')
      ->join('tipos_fases_ordenes as tfo', 'fo.tipo_fase_orden_id', '=', 'tfo.id')
      ->leftJoin('usuarios as u', 'fo.elaborado_por', '=', 'u.id_usuario')
      ->select(
        'fo.ordenes_id',
        DB::raw(
          '
            CASE
                WHEN fo.status = 1 THEN
                    CASE
                        WHEN fo.tipo_fase_orden_id IS NULL THEN
                            (SELECT tipo_fase_orden
                             FROM tipos_fases_ordenes
                             ORDER BY id ASC LIMIT 1)
                        WHEN fo.tipo_fase_orden_id = 4 THEN
                            tfo.tipo_fase_orden  -- Mantiene el nombre original de la fase "4"
                        ELSE
                            (SELECT tipo_fase_orden
                             FROM tipos_fases_ordenes
                             WHERE id = fo.tipo_fase_orden_id + 1 LIMIT 1)
                    END
                ELSE
                    tfo.tipo_fase_orden  -- Si el status es 0, mantén la fase actual
            END as fase_actual',
        ),
        'fo.laboratorio as laboratorio_ultima_fase',
        'fo.observacion as observacion_ultima_fase',
        'fo.fecha_fase as fecha_ultima_fase',
        'fo.elaborado_por',
        'u.nombre as elaborado_por_nombre'
      )
      ->whereRaw('fo.id = (
        SELECT MAX(id)
        FROM fases_ordenes
        WHERE ordenes_id = fo.ordenes_id
    )');

    $ordenes = Ordenes::with([
      'paciente:id_paciente,nombres,celular,apellidos',
      'sucursal:id_sucursal,nombre,ubicacion,ubicacion_maps',
    ])
      ->leftJoin('usuarios', 'ordenes.elaborado_por', '=', 'usuarios.id_usuario')
      ->leftJoinSub($primeraFaseQuery, 'primeras_fases', 'ordenes.id_orden', '=', 'primeras_fases.ordenes_id')
      ->leftJoinSub($ultimaFaseQuery, 'ultimas_fases', 'ordenes.id_orden', '=', 'ultimas_fases.ordenes_id')
      ->leftJoin('sucursales', 'ordenes.id_sucursal', '=', 'sucursales.id_sucursal')
      ->leftJoin('pacientes', 'ordenes.id_paciente', '=', 'pacientes.id_paciente')
      ->select(
        'ordenes.*',
        'usuarios.nombre as elaborado_por_nombre',
        'primeras_fases.laboratorio_primera_fase as laboratorio',
        'primeras_fases.observacion_primera_fase as observacion',
        'primeras_fases.fecha_primera_fase as fecha_fase',
        'primeras_fases.status_primera_fase as status',
        'primeras_fases.dias_transcurridos as dias_transcurridos',
        'primeras_fases.total_fases as total_fases',
        DB::raw("DATE_FORMAT(ordenes.created_at, '%d-%m-%Y') as created_at_formatted"),
        DB::raw("COALESCE(ultimas_fases.fase_actual, 'Nuevo') as fase_actual"),
        'ultimas_fases.elaborado_por_nombre as elaborado_por_fase'
        // DB::raw('CASE WHEN ultimas_fases.fase_actual IS NULL THEN "Nuevo" ELSE ultimas_fases.fase_actual END as fase_actual')
      );
    if (!empty($search)) {
      $ordenes->where(function ($query) use ($search) {
        $query->where('ordenes.id_orden', 'like', "%{$search}%")
          ->orWhere('usuarios.nombre', 'like', "%{$search}%")
          ->orWhere('ordenes.doctor', 'like', "%{$search}%")
          ->orWhere('ordenes.nro_orden_id', 'like', "%{$search}%")
          ->orWhere('ordenes.created_at', 'like', "%{$search}%")
          ->orWhere('ordenes.pagado', 'like', "%{$search}%")
          ->orWhere('sucursales.nombre', 'like', "%{$search}%")
          ->orWhere('pacientes.nombres', 'like', "%{$search}%")
          ->orWhere('pacientes.apellidos', 'like', "%{$search}%")
          ->orWhere('pacientes.celular', 'like', "%{$search}%")
          ->orWhere('primeras_fases.status_primera_fase', 'like', "%{$search}%")
          ->orWhere('primeras_fases.laboratorio_primera_fase', 'like', "%{$search}%")
          ->orWhereRaw("CASE
                WHEN ultimas_fases.fase_actual IS NULL THEN 'Nuevo'
                ELSE ultimas_fases.fase_actual
                END LIKE ?", ["%{$search}%"]);
      });
    }

    if (is_array($lenteContacto) && !empty($lenteContacto)) {
      // Si se selecciona "both", filtra por 0 y 1
      if (in_array('both', $lenteContacto)) {
        $ordenes->whereIn('ordenes.lente_contacto', ['0', '1']);
      } else {
        // Filtra solo por los valores seleccionados (0 o 1)
        $ordenes->whereIn('ordenes.lente_contacto', $lenteContacto);
      }
    }
    if (is_array($fase) && !empty($fase)) {
      $ordenes->where(function ($query) use ($fase) {
        if (in_array('Nuevo', $fase)) {
          // Si busca "Nuevo", debe incluir NULL también
          $query->whereNull('ultimas_fases.fase_actual')
            ->orWhereIn('ultimas_fases.fase_actual', $fase);
        } else {
          $query->whereIn('ultimas_fases.fase_actual', $fase);
        }
      });
    }

    if (is_array($status) && !empty($status)) {
      // Filtrar por valores específicos de status (como Ok, Critico, etc.)
      $ordenes->whereIn('primeras_fases.status_primera_fase', array_filter($status, fn($value) => $value !== null));


      // Si el array contiene null, filtrar por los registros donde el status_primera_fase es null
      if (in_array(null, $status, true)) {
        $ordenes->orWhereNull('primeras_fases.status_primera_fase');
      }
    }

    if (is_array($laboratorio) && !empty($laboratorio)) {
      $ordenes->whereIn('primeras_fases.laboratorio_primera_fase', $laboratorio);
    }

    if (is_array($pagado) && !empty($pagado)) {
      $ordenes->whereIn('ordenes.pagado', $pagado);
    }

    if (is_array($sucursal) && !empty($sucursal)) {
      $ordenes->whereIn('ordenes.id_sucursal', $sucursal);
    }
    if (!empty($fecha)) {
      $dates = explode(' - ', $fecha);
      if (count($dates) === 2) {
        $startDate = $dates[0];
        $endDate = $dates[1];
        $ordenes->whereBetween('ordenes.created_at', [$startDate, $endDate]);
      }
    }

    $paginatedData = $ordenes->orderBy($sortColumn, $sortOrder)
      ->paginate($limit, ['*'], 'page', $page);

    return response()->json([
      'data' => $paginatedData->items(),
      'meta' => [
        'page' => $paginatedData->currentPage(),
        'limit' => $paginatedData->perPage(),
        'total' => $paginatedData->total(),
      ],
      'respuesta' => true,
      'status' => [
        'code' => 200,
        'message' => 'Órdenes retrieved successfully',
      ],
      'mensaje' => 'Órdenes obtenidas correctamente',
    ], 200);
  }

  public function buscarOrdenesRelacionables(Request $request)
  {
    $q = trim((string) $request->query('q', ''));

    $query = Ordenes::query()
      ->leftJoin('pacientes', 'pacientes.id_paciente', '=', 'ordenes.id_paciente')
      ->select(
        'ordenes.id_orden',
        'ordenes.nro_orden_id',
        'ordenes.nro_cotizacion',
        'ordenes.created_at',
        DB::raw("CONCAT(COALESCE(pacientes.nombres,''), ' ', COALESCE(pacientes.apellidos,'')) as paciente")
      )
      ->where(function ($w) {
        $w->whereNull('ordenes.es_cortesia')->orWhere('ordenes.es_cortesia', 0);
      });

    if ($request->filled('excluir')) {
      $query->where('ordenes.id_orden', '!=', (int) $request->query('excluir'));
    }

    if ($request->filled('id')) {
      $query->where('ordenes.id_orden', (int) $request->query('id'));
    } elseif ($q !== '') {
      $like = "%{$q}%";
      $query->where(function ($w) use ($like) {
        $w->where('ordenes.nro_orden_id', 'like', $like)
          ->orWhere('ordenes.nro_cotizacion', 'like', $like)
          ->orWhere(DB::raw("CONCAT(COALESCE(pacientes.nombres,''), ' ', COALESCE(pacientes.apellidos,''))"), 'like', $like);
      });
    }

    return response()->json([
      'respuesta' => true,
      'data' => $query->orderByDesc('ordenes.id_orden')->limit(10)->get(),
    ]);
  }

  public function createOrdenes(Request $request)
  {
    $validator = Validator::make($request->all(), [
      "id_paciente" => 'nullable|integer',
      'id_cliente' => 'nullable|integer',
      'id_sucursal' => 'nullable|integer',
      'tipo_lente' => 'required|string|in:aro,contacto,onefit,onefitmed',

      'es_cortesia' => 'nullable|boolean',
      'id_orden_relacionada' => 'nullable|integer|exists:ordenes,id_orden',
      'nro_cotizacion' => 'required_unless:es_cortesia,1,true|nullable|string|max:100',
      'cotizacion_estado' => 'nullable|string|max:100',
      'cotizacion_fecha' => 'nullable|string|max:50',
      'cotizacion_subtotal' => 'nullable|numeric',
      'cotizacion_total' => 'nullable|numeric',
      'nro_factura' => 'nullable|string|max:144',
      'elaborado_por' => 'nullable|integer',

      'esfera_od' => 'nullable|string|max:255',
      'esfera_oi' => 'nullable|string|max:255',
      'cilindro_od' => 'nullable|string|max:255',
      'cilindro_oi' => 'nullable|string|max:255',
      'eje_od' => 'nullable|string|max:255',
      'eje_oi' => 'nullable|string|max:255',
      'add_od' => 'nullable|string|max:255',
      'add_oi' => 'nullable|string|max:255',
      'prisma_od' => 'nullable|string|max:255',
      'prisma_oi' => 'nullable|string|max:255',
      'distancia_od' => 'nullable|string|max:255',
      'distancia_oi' => 'nullable|string|max:255',
      'altura_od' => 'nullable|string|max:255',
      'altura_oi' => 'nullable|string|max:255',

      'tipo_cristal_od' => 'nullable|string|max:255',
      'tipo_cristal_oi' => 'nullable|string|max:255',
      'tipo_corredor' => 'nullable|string|max:255',
      'material_od' => 'nullable|string|max:255',
      'material_oi' => 'nullable|string|max:255',
      'tratamientos_od' => 'nullable|string|max:255',
      'tratamientos_oi' => 'nullable|string|max:255',

      'aro_centevi' => 'nullable|integer|min:0|max:1',
      'aro_propio' => 'nullable|integer|min:0|max:1',

      'codigo_cristal' => 'nullable|string|max:255',
      'color' => 'nullable|string|max:255',
      'marca' => 'nullable|string|max:255',
      'marca_oi' => 'nullable|string|max:255',
      'tipo_aro' => 'nullable|string|max:255',
      'doctor' => 'nullable|string|max:255',
      'observaciones' => 'nullable|string|max:400',

      'l_uno' => 'nullable|string|max:255',
      'l_dos' => 'nullable|string|max:255',
      'l_tres' => 'nullable|string|max:255',
      'l_cuatro' => 'nullable|string|max:255',
      'l_cinco' => 'nullable|string|max:255',

      // OneFit
      'poder_od' => 'nullable|string|max:100',
      'poder_oi' => 'nullable|string|max:100',
      'dia_od' => 'nullable|string|max:100',
      'dia_oi' => 'nullable|string|max:100',
      'edge_od' => 'nullable|string|max:100',
      'edge_oi' => 'nullable|string|max:100',
      'pfsd_od' => 'nullable|string|max:100',
      'pfsd_oi' => 'nullable|string|max:100',
      'cb_od' => 'nullable|string|max:100',
      'cb_oi' => 'nullable|string|max:100',
      'ct_od' => 'nullable|string|max:100',
      'ct_oi' => 'nullable|string|max:100',

      // OneFit Med
      'sag_od' => 'nullable|string|max:100',
      'sag_oi' => 'nullable|string|max:100',
      'mid_od' => 'nullable|string|max:100',
      'mid_oi' => 'nullable|string|max:100',
      'lim_od' => 'nullable|string|max:100',
      'lim_oi' => 'nullable|string|max:100',
      'edg_od' => 'nullable|string|max:100',
      'edg_oi' => 'nullable|string|max:100',
    ]);

    if ($validator->fails()) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Validation errors',
        'data' => $validator->errors(),
        'mensaje_dev' => 'Oops, validation errors occurred.'
      ], 400);
    }

    $esCortesia = $request->boolean('es_cortesia');
    $nroCotizacion = trim((string) $request->input('nro_cotizacion', ''));

    if ($esCortesia && $nroCotizacion !== '' && (float) $request->input('cotizacion_total', 0) > 0) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Una orden de cortesía solo puede tener una cotización con monto 0.00.',
      ], 422);
    }

    $ordenConCotizacion = $nroCotizacion !== ''
      ? Ordenes::where('nro_cotizacion', $nroCotizacion)->first()
      : null;

    if ($ordenConCotizacion) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => "La cotización {$nroCotizacion} ya esta asignada a la orden {$ordenConCotizacion->nro_orden_id}, favor de revisar el número de cotización.",
      ], 409);
    }

    try {
      DB::beginTransaction();

      $nroOrden = NroOrden::create([]);

      $tipoLente = $request->input('tipo_lente');

      $lenteContacto = 0;
      $lenteEscleralOnefit = 0;
      $lenteEscleralOnefitMed = 0;

      switch ($tipoLente) {
        case 'contacto':
          $lenteContacto = 1;
          break;

        case 'onefit':
          $lenteEscleralOnefit = 1;
          break;

        case 'onefitmed':
          $lenteEscleralOnefitMed = 1;
          break;

        case 'aro':
        default:
          break;
      }

      $defaults = [
        'elaborado_por' => 0,

        'esfera_od' => '',
        'esfera_oi' => '',
        'cilindro_od' => '',
        'cilindro_oi' => '',
        'eje_od' => '',
        'eje_oi' => '',
        'add_od' => '',
        'add_oi' => '',
        'prisma_od' => '',
        'prisma_oi' => '',
        'distancia_od' => '',
        'distancia_oi' => '',
        'altura_od' => '',
        'altura_oi' => '',

        'tipo_cristal_od' => '',
        'tipo_cristal_oi' => '',
        'tipo_corredor' => '',
        'material_od' => '',
        'material_oi' => '',
        'tratamientos_od' => '',
        'tratamientos_oi' => '',

        'aro_centevi' => 0,
        'aro_propio' => 0,

        'codigo_cristal' => '',
        'color' => '',
        'marca' => '',
        'marca_oi' => '',
        'tipo_aro' => '',
        'doctor' => '',
        'observaciones' => '',

        'l_uno' => '',
        'l_dos' => '',
        'l_tres' => '',
        'l_cuatro' => '',
        'l_cinco' => '',

        // OneFit
        'poder_od' => '',
        'poder_oi' => '',
        'dia_od' => '',
        'dia_oi' => '',
        'edge_od' => '',
        'edge_oi' => '',
        'pfsd_od' => '',
        'pfsd_oi' => '',
        'cb_od' => '',
        'cb_oi' => '',
        'ct_od' => '',
        'ct_oi' => '',

        // OneFit Med
        'sag_od' => '',
        'sag_oi' => '',
        'mid_od' => '',
        'mid_oi' => '',
        'lim_od' => '',
        'lim_oi' => '',
        'edg_od' => '',
        'edg_oi' => '',

        // Cortesía (0) solo para órdenes creadas como cortesía
        'pagado' => $esCortesia ? 0 : 2,

        // Estos valores NO vienen del frontend
        'lente_contacto' => $lenteContacto,
        'lente_escleral_onefit_med' => $lenteEscleralOnefitMed,
        'lente_escleral_onefit' => $lenteEscleralOnefit,

        'nro_orden_id' => $nroOrden->id,
        'nro_cotizacion' => 0,
        'nro_factura' => ''
      ];


      $tipoCristalOd = $request->input('tipo_cristal_od');
      $tipoCristalOi = $request->input('tipo_cristal_oi');

      $codigoCristal = $tipoCristalOd
        ? explode(' | ', $tipoCristalOd)[0]
        : ($tipoCristalOi
          ? explode(' | ', $tipoCristalOi)[0]
          : null);

      $data = array_merge(
        $defaults,
        $request->except([
          'tipo_lente',
          'lente_contacto',
          'lente_escleral_onefit',
          'lente_escleral_onefit_med',
        ]),
        [
          'codigo_cristal' => $codigoCristal,
          'lente_contacto' => $lenteContacto,
          'lente_escleral_onefit' => $lenteEscleralOnefit,
          'lente_escleral_onefit_med' => $lenteEscleralOnefitMed,
          'cotizacion_total_inicial' => $request->input('cotizacion_total'),
          'es_cortesia' => $esCortesia ? 1 : 0,
          'id_orden_relacionada' => $esCortesia ? $request->input('id_orden_relacionada') : null,
          'nro_cotizacion' => $nroCotizacion !== '' ? $nroCotizacion : 0,
        ]
      );

      $orden = Ordenes::create($data);

      DB::commit();

      return response()->json([
        'respuesta' => true,
        'mensaje' => 'Orden registrada correctamente',
        'data' => [$orden],
        'mensaje_dev' => null
      ], 201);
    } catch (\Exception $e) {
      DB::rollBack();

      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Error al registrar la orden',
        'mensaje_dev' => $e->getMessage()
      ], 500);
    }
  }

  public function validarAnticipos($id_orden)
  {
    try {
      $noCerrados = app(AnticiposSyncService::class)->anticiposNoCerradosDeOrden((int) $id_orden);
    } catch (\Throwable $e) {
      Log::error('Error verificando anticipos de la orden en Interfuerza', ['id_orden' => $id_orden, 'error' => $e->getMessage()]);
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'No se pudo verificar el estado de los anticipos en Interfuerza. Intente nuevamente.',
      ], 502);
    }

    return response()->json([
      'respuesta' => true,
      'pendientes' => $noCerrados->map(fn($a) => [
        'referencia' => $a->referencia,
        'monto' => $a->monto,
        'estado' => $a->estado,
      ])->values(),
    ]);
  }

  // Fecha desde la que se revisan las órdenes abonadas con anticipos
  private const FECHA_INICIO_VERIFICACION_PAGOS = '2026-10-01';

  // Órdenes abonadas (pagado = 2), no canceladas, con anticipos aplicados, desde el 01/10/2026
  public function ordenesAbonadasConAnticipos()
  {
    $ordenes = DB::table('ordenes')
      ->leftJoin('pacientes', 'ordenes.id_paciente', '=', 'pacientes.id_paciente')
      ->leftJoin('sucursales', 'ordenes.id_sucursal', '=', 'sucursales.id_sucursal')
      ->joinSub(
        DB::table('orden_anticipos')
          ->select('id_orden', DB::raw('COUNT(*) as total_anticipos'), DB::raw('SUM(monto_aplicado) as total_aplicado'))
          ->where('monto_aplicado', '>', 0)
          ->groupBy('id_orden'),
        'ap',
        'ordenes.id_orden',
        '=',
        'ap.id_orden'
      )
      ->where('ordenes.pagado', 2)
      ->where(fn($q) => $q->where('ordenes.cancelada', 0)->orWhereNull('ordenes.cancelada'))
      ->where('ordenes.created_at', '>=', self::FECHA_INICIO_VERIFICACION_PAGOS)
      ->orderBy('ordenes.created_at')
      ->select(
        'ordenes.id_orden',
        'ordenes.nro_orden_id',
        'ordenes.nro_cotizacion',
        'ordenes.created_at as fecha_orden',
        'sucursales.nombre as sucursal',
        DB::raw("TRIM(CONCAT(COALESCE(pacientes.nombres, ''), ' ', COALESCE(pacientes.apellidos, ''))) as paciente"),
        'ap.total_anticipos',
        'ap.total_aplicado'
      )
      ->get();

    return response()->json([
      'respuesta' => true,
      'desde' => self::FECHA_INICIO_VERIFICACION_PAGOS,
      'data' => $ordenes,
    ]);
  }

  // Para crontab: verifica TODAS las órdenes abonadas con anticipos aplicados desde el 01/10/2026
  // hasta hoy (misma lógica del botón). Usa un lock para que dos ejecuciones no se acumulen.
  public function verificarPagosAnticiposCron()
  {
    $lock = Cache::lock('cron-verificar-pagos-anticipos', 60 * 60);

    if (!$lock->get()) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Ya hay una verificación en curso. Se omite esta ejecución.',
      ], 409);
    }

    try {
      set_time_limit(0);
      $inicio = now();

      $ids = collect($this->ordenesAbonadasConAnticipos()->getData(true)['data'])->pluck('id_orden');

      $resultados = $ids->map(function ($id) {
        $res = $this->verificarPagoAnticiposOrden($id)->getData(true);

        return [
          'id_orden' => $id,
          'resultado' => $res['resultado'] ?? 'error',
          'mensaje' => $res['mensaje'] ?? null,
        ];
      })->values();

      $resumen = [
        'desde' => self::FECHA_INICIO_VERIFICACION_PAGOS,
        'hasta' => now()->toDateString(),
        'verificadas' => $resultados->count(),
        'pasaron_a_pagado' => $resultados->where('resultado', 'pagado')->count(),
        'siguen_abonado' => $resultados->where('resultado', 'pendiente')->count(),
        'omitidas' => $resultados->where('resultado', 'omitida')->count(),
        'errores' => $resultados->where('resultado', 'error')->count(),
        'duracion_segundos' => $inicio->diffInSeconds(now()),
      ];

      Log::info('Cron verificación de pagos de anticipos', $resumen);

      return response()->json([
        'respuesta' => true,
        'resumen' => $resumen,
        'data' => $resultados,
      ]);
    } finally {
      $lock->release();
    }
  }

  // Verifica solo las órdenes indicadas (las visibles en la tabla de /ordenes) que estén
  // abonadas y tengan anticipos aplicados. Misma lógica que verificarPagoAnticiposOrden.
  public function verificarPagosAnticiposLote(Request $request)
  {
    $request->validate([
      'ids' => 'required|array|max:100',
      'ids.*' => 'integer',
    ]);

    $candidatas = DB::table('ordenes')
      ->whereIn('id_orden', $request->input('ids'))
      ->where('pagado', 2)
      ->where(fn($q) => $q->where('cancelada', 0)->orWhereNull('cancelada'))
      ->whereExists(function ($q) {
        $q->select(DB::raw(1))
          ->from('orden_anticipos')
          ->whereColumn('orden_anticipos.id_orden', 'ordenes.id_orden')
          ->where('orden_anticipos.monto_aplicado', '>', 0);
      })
      ->pluck('id_orden');

    $resultados = $candidatas->map(function ($id) {
      $res = $this->verificarPagoAnticiposOrden($id)->getData(true);

      return [
        'id_orden' => $id,
        'resultado' => $res['resultado'] ?? 'error',
        'mensaje' => $res['mensaje'] ?? null,
      ];
    })->values();

    return response()->json([
      'respuesta' => true,
      'verificadas' => $resultados->count(),
      'pasaron_a_pagado' => $resultados->where('resultado', 'pagado')->count(),
      'data' => $resultados,
    ]);
  }

  // Misma lógica que el botón abonado -> pagado: si todos los anticipos de la orden
  // están CLOSED en Interfuerza, la orden pasa a pagado (1); si no, queda igual.
  public function verificarPagoAnticiposOrden($id_orden)
  {
    $orden = Ordenes::find($id_orden);

    if (!$orden) {
      return response()->json(['respuesta' => false, 'resultado' => 'error', 'mensaje' => 'Orden no encontrada'], 404);
    }

    if ((int) $orden->pagado !== 2) {
      return response()->json([
        'respuesta' => true,
        'resultado' => 'omitida',
        'mensaje' => 'La orden ya no está en abonado',
        'pendientes' => [],
      ]);
    }

    $tieneAnticiposAplicados = DB::table('orden_anticipos')
      ->where('id_orden', $id_orden)
      ->where('monto_aplicado', '>', 0)
      ->exists();

    if (!$tieneAnticiposAplicados) {
      return response()->json([
        'respuesta' => true,
        'resultado' => 'omitida',
        'mensaje' => 'La orden no tiene anticipos aplicados',
        'pendientes' => [],
      ]);
    }

    try {
      $noCerrados = app(AnticiposSyncService::class)->anticiposNoCerradosDeOrden((int) $id_orden);
    } catch (\Throwable $e) {
      Log::error('Error verificando anticipos de la orden en Interfuerza', ['id_orden' => $id_orden, 'error' => $e->getMessage()]);
      return response()->json([
        'respuesta' => false,
        'resultado' => 'error',
        'mensaje' => 'No se pudo verificar el estado de los anticipos en Interfuerza.',
      ], 502);
    }

    if ($noCerrados->isNotEmpty()) {
      return response()->json([
        'respuesta' => true,
        'resultado' => 'pendiente',
        'mensaje' => $noCerrados->count() === 1
          ? 'Hay 1 anticipo que no está en CLOSED'
          : "Hay {$noCerrados->count()} anticipos que no están en CLOSED",
        'pendientes' => $noCerrados->map(fn($a) => [
          'referencia' => $a->referencia,
          'monto' => $a->monto,
          'estado' => $a->estado,
        ])->values(),
      ]);
    }

    $orden->update(['pagado' => 1]);

    return response()->json([
      'respuesta' => true,
      'resultado' => 'pagado',
      'mensaje' => 'Todos los anticipos están en CLOSED. La orden pasó a pagado',
      'pendientes' => [],
    ]);
  }

  public function updateOrden(Request $request, $id_orden)
  {
    $orden = Ordenes::find($id_orden);

    if (!$orden) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Orden no encontrada',
        'mensaje_dev' => "Order with ID {$id_orden} does not exist",
      ], 404);
    }

    $validator = Validator::make($request->all(), [
      'id_paciente' => 'nullable|integer',
      'id_cliente' => 'nullable|integer',
      'id_sucursal' => 'nullable|integer',
      'nro_factura' => 'nullable|string|max:144',
      'elaborado_por' => 'nullable|integer',
      'es_cortesia' => 'nullable|boolean',
      'id_orden_relacionada' => 'nullable|integer|exists:ordenes,id_orden|not_in:' . $orden->id_orden,
      // "sometimes": las actualizaciones parciales (ej. solo { pagado }) no envían nro_cotizacion
      'nro_cotizacion' => 'sometimes|required_unless:es_cortesia,1,true|nullable|string|max:100',
      'cotizacion_total_validar' => 'nullable|numeric',

      'esfera_od' => 'nullable|string|max:255',
      'esfera_oi' => 'nullable|string|max:255',

      'cilindro_od' => 'nullable|string|max:255',
      'cilindro_oi' => 'nullable|string|max:255',

      'eje_od' => 'nullable|string|max:255',
      'eje_oi' => 'nullable|string|max:255',

      'add_od' => 'nullable|string|max:255',
      'add_oi' => 'nullable|string|max:255',

      'prisma_od' => 'nullable|string|max:255',
      'prisma_oi' => 'nullable|string|max:255',

      'distancia_od' => 'nullable|string|max:255',
      'distancia_oi' => 'nullable|string|max:255',

      'altura_od' => 'nullable|string|max:255',
      'altura_oi' => 'nullable|string|max:255',

      'material_od' => 'nullable|string|max:255',
      'material_oi' => 'nullable|string|max:255',

      'tratamientos_od' => 'nullable|string|max:255',
      'tratamientos_oi' => 'nullable|string|max:255',

      'tipo_cristal_od' => 'nullable|string|max:255',
      'tipo_cristal_oi' => 'nullable|string|max:255',
      'pagado' => 'nullable|integer',
      'tipo_corredor' => 'nullable|string|max:255',

      'aro_centevi' => 'nullable|integer|min:0|max:1',
      'aro_propio' => 'nullable|integer|min:0|max:1',

      'codigo' => 'nullable|string|max:255',
      'color' => 'nullable|string|max:255',
      'tipo_aro' => 'nullable|string|max:255',

      'marca' => 'nullable|string|max:255',
      'marca_oi' => 'nullable|string|max:255',

      'doctor' => 'nullable|string|max:255',

      'observaciones' => 'nullable|string|max:400',

      'l_uno' => 'nullable|string|max:255',
      'l_dos' => 'nullable|string|max:255',
      'l_tres' => 'nullable|string|max:255',
      'l_cuatro' => 'nullable|string|max:255',
      'l_cinco' => 'nullable|string|max:255',


      'poder_od' => 'nullable|string|max:255',
      'poder_oi' => 'nullable|string|max:255',

      'dia_od' => 'nullable|string|max:255',
      'dia_oi' => 'nullable|string|max:255',

      'edge_od' => 'nullable|string|max:255',
      'edge_oi' => 'nullable|string|max:255',

      'pfsd_od' => 'nullable|string|max:255',
      'pfsd_oi' => 'nullable|string|max:255',

      'cb_od' => 'nullable|string|max:255',
      'cb_oi' => 'nullable|string|max:255',

      'ct_od' => 'nullable|string|max:255',
      'ct_oi' => 'nullable|string|max:255',

      'sag_od' => 'nullable|string|max:255',
      'sag_oi' => 'nullable|string|max:255',

      'mid_od' => 'nullable|string|max:255',
      'mid_oi' => 'nullable|string|max:255',

      'lim_od' => 'nullable|string|max:255',
      'lim_oi' => 'nullable|string|max:255',

      'edg_od' => 'nullable|string|max:255',
      'edg_oi' => 'nullable|string|max:255',

      'lente_contacto' => 'nullable|integer|min:0|max:1',

      'lente_escleral_onefit' => 'nullable|integer|min:0|max:1',

      'lente_escleral_onefit_med' => 'nullable|integer|min:0|max:1',
    ]);

    if ($validator->fails()) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Errores de validación',
        'data' => $validator->errors(),
      ], 400);
    }

    $esCortesiaUpd = $request->has('es_cortesia') ? $request->boolean('es_cortesia') : (bool) $orden->es_cortesia;
    $nroCotizacionUpd = trim((string) $request->input('nro_cotizacion', $orden->nro_cotizacion));
    if ($nroCotizacionUpd === '0') $nroCotizacionUpd = '';

    if ($esCortesiaUpd && $nroCotizacionUpd !== '') {
      $totalValidar = $request->filled('cotizacion_total_validar')
        ? (float) $request->input('cotizacion_total_validar')
        : (float) $orden->cotizacion_total;
      if ($totalValidar > 0) {
        return response()->json([
          'respuesta' => false,
          'mensaje' => 'Una orden de cortesía solo puede tener una cotización con monto 0.00.',
        ], 422);
      }
    }

    // El estado de pago "Cortesía" (0) solo se permite en órdenes de cortesía
    if ($request->has('pagado') && (int) $request->input('pagado') === 0 && !$esCortesiaUpd) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Solo las órdenes creadas como cortesía pueden quedar en estado Cortesía.',
      ], 422);
    }

    // Pasar a pagado (1): si la orden tiene anticipos aplicados, todos deben estar CLOSED en Interfuerza.
    // Se valida aquí para que aplique venga de donde venga el cambio (no solo el botón de /ordenes).
    if ($request->has('pagado') && (int) $request->input('pagado') === 1 && (int) $orden->pagado !== 1) {
      try {
        $noCerrados = app(AnticiposSyncService::class)->anticiposNoCerradosDeOrden((int) $orden->id_orden);
      } catch (\Throwable $e) {
        Log::error('Error verificando anticipos al pasar la orden a pagado', ['id_orden' => $orden->id_orden, 'error' => $e->getMessage()]);
        return response()->json([
          'respuesta' => false,
          'mensaje' => 'No se pudo verificar el estado de los anticipos en Interfuerza. Intente nuevamente.',
        ], 502);
      }

      if ($noCerrados->isNotEmpty()) {
        return response()->json([
          'respuesta' => false,
          'mensaje' => $noCerrados->count() === 1
            ? 'No se puede pasar a pagado: hay 1 anticipo que no está en CLOSED.'
            : "No se puede pasar a pagado: hay {$noCerrados->count()} anticipos que no están en CLOSED.",
          'pendientes' => $noCerrados->map(fn($a) => [
            'referencia' => $a->referencia,
            'monto' => $a->monto,
            'estado' => $a->estado,
          ])->values(),
        ], 422);
      }
    }

    try {

      DB::beginTransaction();

      $tipoCristalOd = $request->input(
        'tipo_cristal_od',
        $orden->tipo_cristal_od
      );

      $tipoCristalOi = $request->input(
        'tipo_cristal_oi',
        $orden->tipo_cristal_oi
      );

      $codigoCristal = $orden->codigo_cristal;

      if ($tipoCristalOd) {

        $codigoCristal = explode(
          ' | ',
          $tipoCristalOd
        )[0];
      } elseif ($tipoCristalOi) {

        $codigoCristal = explode(
          ' | ',
          $tipoCristalOi
        )[0];
      }

      $data = $request->only([
        'id_paciente',
        'id_cliente',
        'nro_cotizacion',
        'id_sucursal',
        'nro_factura',
        'elaborado_por',
        'esfera_od',
        'esfera_oi',
        'cilindro_od',
        'cilindro_oi',
        'eje_od',
        'eje_oi',
        'add_od',
        'add_oi',
        'prisma_od',
        'prisma_oi',
        'distancia_od',
        'distancia_oi',
        'altura_od',
        'altura_oi',
        'tipo_cristal_od',
        'tipo_cristal_oi',
        'tipo_corredor',
        'material_od',
        'material_oi',
        'tratamientos_od',
        'tratamientos_oi',
        'aro_centevi',
        'aro_propio',
        'codigo',
        'color',
        'tipo_aro',
        'marca',
        'marca_oi',
        'doctor',
        'observaciones',
        'l_uno',
        'l_dos',
        'l_tres',
        'l_cuatro',
        'l_cinco',
        'poder_od',
        'poder_oi',
        'dia_od',
        'dia_oi',
        'edge_od',
        'edge_oi',
        'pfsd_od',
        'pfsd_oi',
        'cb_od',
        'cb_oi',
        'ct_od',
        'ct_oi',
        'sag_od',
        'sag_oi',
        'mid_od',
        'mid_oi',
        'lim_od',
        'lim_oi',
        'edg_od',
        'edg_oi',
        'lente_contacto',
        'lente_escleral_onefit',
        'lente_escleral_onefit_med',
        'pagado',
      ]);
      $data['codigo_cristal'] = $codigoCristal;
      if ($request->has('nro_cotizacion')) {
        $data['nro_cotizacion'] = $nroCotizacionUpd !== '' ? $nroCotizacionUpd : 0;
      }
      if ($request->has('es_cortesia')) {
        $data['es_cortesia'] = $esCortesiaUpd ? 1 : 0;
        $data['id_orden_relacionada'] = $esCortesiaUpd ? $request->input('id_orden_relacionada') : null;
        // Mantener el estado de pago coherente con el flag de cortesía
        if ($esCortesiaUpd && !(bool) $orden->es_cortesia) {
          $data['pagado'] = 0;
        } elseif (!$esCortesiaUpd && (int) ($data['pagado'] ?? $orden->pagado) === 0) {
          $data['pagado'] = 2;
        }
      }
      $orden->update($data);

      DB::commit();

      return response()->json([
        'respuesta' => true,
        'mensaje' => 'Orden actualizada correctamente',
        'data' => $orden->fresh(),
      ], 200);
    } catch (\Exception $e) {

      DB::rollBack();

      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Error al actualizar la orden',
        'mensaje_dev' => $e->getMessage(),
      ], 500);
    }
  }


  public function deleteOrden($id_orden)
  {
    $orden = Ordenes::find($id_orden);

    if (!$orden) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Orden no encontrada',
        'mensaje_dev' => "Order with ID {$id_orden} does not exist",
      ], 404);
    }

    try {
      DB::beginTransaction();

      $pedidoId = $orden->id_pedido;

      // Liberar los anticipos aplicados a esta orden (FK fk_oa_orden)
      DB::table('orden_anticipos')->where('id_orden', $orden->id_orden)->delete();

      $orden->delete();

      if ($pedidoId) {
        $pedido = Pedido::find($pedidoId);

        if ($pedido) {
          $otrasOrdenes = Ordenes::where('id_pedido', $pedidoId)->count();
          $otrasCorrecciones = CorrecionesOrdenes::where('id_pedido', $pedidoId)->count();

          if ($otrasOrdenes === 0 && $otrasCorrecciones === 0) {
            $pedido->delete();
          }
        }
      }

      DB::commit();

      return response()->json([
        'respuesta' => true,
        'mensaje' => 'Orden eliminada correctamente',
        'mensaje_dev' => null,
      ], 200);
    } catch (\Exception $e) {
      DB::rollBack();

      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Error al eliminar la orden',
        'mensaje_dev' => $e->getMessage(),
      ], 500);
    }
  }


  public function tipoFasesOrdenes($idOrden)
  {
    $tiposFases = TiposFasesOrdenes::with([
      'fasesOrdenes' => function ($query) use ($idOrden) {
        $query->where('ordenes_id', $idOrden);
      },
      'fasesCorreccionesOrdenes' => function ($query) use ($idOrden) {
        $query->where('correccion_ordenes_id', $idOrden);
      }
    ])->get();

    return response()->json([
      'data' => $tiposFases,
      'status' => [
        'code' => 200
      ],
    ]);
  }


  public function createTiposFasesOrdenes(Request $request)
  {
    $validatedData = $request->validate([
      'tipo_fase_orden' => 'required|string|max:45',
    ]);

    $tipoFaseOrden = TiposFasesOrdenes::create($validatedData);

    return response()->json([
      'message' => 'Tipo de fase de orden creado exitosamente',
      'data' => $tipoFaseOrden,
    ], 201);
  }

  public function fasesOrdenes()
  {
    $fasesOrdenes = FasesOrdenes::with('tipoFaseOrden')->get();
    return response()->json([
      'data' => $fasesOrdenes,
      'status' => [
        'code' => 200
      ]
    ]);
  }

  public function createFasesOrdenes(Request $request)
  {
    $validatedData = $request->validate([
      'tipo_fase_orden_id' => 'required|exists:tipos_fases_ordenes,id',
      'ordenes_id' => 'required|integer',
      'laboratorio' => 'nullable|string|max:45',
      'fecha_fase' => 'nullable|string|max:45',
      'observacion' => 'nullable|string|max:400',
      'proveedor_material' => 'nullable|string|max:255',
      'status' => 'nullable|integer|min:0|max:1',
      'created_at' => 'nullable|date_format:Y-m-d H:i:s',
      'elaborado_por' => 'required|integer',
      'base_ojo_izquierdo_id' => 'nullable|integer',
      'base_ojo_derecho_id' => 'nullable|integer',
    ]);

    DB::beginTransaction();

    try {

      if ($validatedData['tipo_fase_orden_id'] == 3 && ($validatedData['status'] ?? null) == 1) {
        $orden = Ordenes::with('pedido')->find($validatedData['ordenes_id']);

        if (!$orden) {
          DB::rollBack();
          return response()->json(['message' => 'Orden no encontrada.'], 404);
        }

        if (!$orden->lente_contacto) {
          if (is_null($orden->id_pedido) || ($orden->pedido && $orden->pedido->estado === 'Pendiente')) {
            DB::rollBack();
            return response()->json([
              'message' => 'No se puede avanzar a la fase Listo. El pedido material está en Pendiente.',
            ], 422);
          }
        }

        Log::info('PERMITIDO - pasa la validación');
      }

      $existingFase = FasesOrdenes::where('ordenes_id', $validatedData['ordenes_id'])
        ->where('tipo_fase_orden_id', $validatedData['tipo_fase_orden_id'])
        ->first();

      if ($existingFase) {
        $updated = $existingFase->update([
          'laboratorio' => $validatedData['laboratorio'],
          'observacion' => $validatedData['observacion'],
          'proveedor_material' => $validatedData['proveedor_material'],
          'fecha_fase' => $validatedData['fecha_fase'],
          'status' => $validatedData['status'] ?? $existingFase->status,
          'created_at' => $validatedData['created_at'] ?? $existingFase->created_at,
          'elaborado_por' => $validatedData['elaborado_por'],
          'base_ojo_izquierdo_id' => $validatedData['base_ojo_izquierdo_id'] ?? null,
          'base_ojo_derecho_id' => $validatedData['base_ojo_derecho_id']  ?? null,
        ]);

        if ($updated && isset($validatedData['status']) && $validatedData['status'] == 0) {
          FasesOrdenes::where('ordenes_id', $validatedData['ordenes_id'])
            ->where('tipo_fase_orden_id', '>', $validatedData['tipo_fase_orden_id'])
            ->delete();
        }

        DB::commit();
        return response()->json([
          'message' => 'Fase de orden actualizada exitosamente',
          'data' => $existingFase,
        ], 200);
      } else {
        $faseOrden = FasesOrdenes::create(array_merge(
          $validatedData,
          ['created_at' => $validatedData['created_at'] ?? now()]
        ));

        DB::commit();
        return response()->json([
          'message' => 'Fase de orden creada exitosamente',
          'data' => $faseOrden,
        ], 201);
      }
    } catch (\Exception $e) {
      DB::rollBack();
      return response()->json([
        'message' => 'Error al procesar la fase de orden.',
        'error' => $e->getMessage(),
      ], 500);
    }
  }

  public function updateFasesOrdenes(Request $request, $id)
  {
    // Validar los datos de entrada
    $validatedData = $request->validate([
      'tipo_fase_orden_id' => 'nullable|exists:tipos_fases_ordenes,id',
      'ordenes_id' => 'nullable|integer',
      'laboratorio' => 'nullable|string|max:45',
      'fecha_fase' => 'nullable|string|max:45',
      'observacion' => 'nullable|string|max:400',
      'elaborado_por' => 'nullable|string|max:100', // Agregado
      'created_at' => 'nullable|date_format:Y-m-d H:i:s',
      'updated_at' => 'nullable|date_format:Y-m-d H:i:s',
    ]);

    // Buscar la fase de orden por ID
    $faseOrden = FasesOrdenes::find($id);

    if (!$faseOrden) {
      return response()->json([
        'message' => 'Fase de orden no encontrada.',
      ], 404);
    }

    try {
      // Actualizar los datos del registro
      $faseOrden->update(array_filter($validatedData)); // array_filter elimina valores nulos

      return response()->json([
        'message' => 'Fase de orden actualizada exitosamente.',
        'data' => $faseOrden,
      ], 200);
    } catch (\Exception $e) {
      return response()->json([
        'message' => 'Error al actualizar la fase de orden. Inténtalo nuevamente.',
        'error' => $e->getMessage(),
      ], 500);
    }
  }

  public function updateLaboratorioEnviado(Request $request, $id)
  {
    $validatedData = $request->validate([
      'laboratorio' => 'required|string|max:45',
      'tipo' => 'required|in:orden,correccion',
      'id_orden' => 'nullable|exists:ordenes,id_orden',
      'id_correccion' => 'nullable|exists:correciones_ordenes,id',
      'observacion' => 'nullable|string|max:500',
      'receta_od' => 'nullable|string|max:100',
      'receta_oi' => 'nullable|string|max:100',
      'add_od' => 'nullable|string|max:20',
      'add_oi' => 'nullable|string|max:20',
      'prisma_od' => 'nullable|string|max:100',
      'prisma_oi' => 'nullable|string|max:100',
      'material' => 'nullable|string|max:150',
      'esfera_od' => 'nullable|string|max:20',
      'esfera_oi' => 'nullable|string|max:20',
      'cilindro_od' => 'nullable|string|max:20',
      'cilindro_oi' => 'nullable|string|max:20',
      'eje_od' => 'nullable|string|max:20',
      'eje_oi' => 'nullable|string|max:20',
      'tipo_cristal_od' => 'nullable|string|max:150',
      'tipo_cristal_oi' => 'nullable|string|max:150',
      'material_od' => 'nullable|string|max:150',
      'material_oi' => 'nullable|string|max:150',
      'tratamientos_od' => 'nullable|string|max:255',
      'tratamientos_oi' => 'nullable|string|max:255',
      'ojo' => 'nullable|in:ambos,od,oi',
      'tipo_base_od' => 'nullable|string|max:50',
      'tipo_base_oi' => 'nullable|string|max:50',
    ]);

    return DB::transaction(function () use ($validatedData, $id, $request) {

      try {

        if ($request->tipo === 'orden') {

          $faseOrden = FasesOrdenes::find($id);

          if (!$faseOrden) {
            return response()->json([
              'message' => 'Fase de orden no encontrada.',
            ], 404);
          }

          if ((int) $faseOrden->tipo_fase_orden_id !== 2) {
            return response()->json([
              'message' => 'Solo se puede actualizar el laboratorio en la fase Enviado.',
            ], 400);
          }
        } else {

          $faseOrden = FasesCorreccionesOrdenes::find($id);

          if (!$faseOrden) {
            return response()->json([
              'message' => 'Fase de corrección no encontrada.',
            ], 404);
          }

          if ((int) $faseOrden->tipo_fase_correccion_orden_id !== 2) {
            return response()->json([
              'message' => 'Solo se puede actualizar el laboratorio en la fase Enviado.',
            ], 400);
          }
        }


        $nuevoLaboratorio = trim($validatedData['laboratorio']);

        $faseOrden->laboratorio = $nuevoLaboratorio;
        $faseOrden->updated_at = now();
        $faseOrden->save();

        $tipo = $request->tipo;
        $orden = null;
        $correccion = null;

        if ($tipo === 'orden') {
          $orden = Ordenes::findOrFail($request->id_orden);
        } else {
          $correccion = CorrecionesOrdenes::findOrFail($request->id_correccion);
        }

        if (strtolower($nuevoLaboratorio) !== 'centilab') {

          $idPedidoActual = $tipo === 'orden'
            ? $orden->id_pedido
            : $correccion->id_pedido;

          if ($idPedidoActual) {
            $pedidoAnterior = Pedido::find($idPedidoActual);
            if ($pedidoAnterior) {
              if ($tipo === 'orden') {
                Ordenes::where('id_pedido', $pedidoAnterior->id_pedido)
                  ->update([
                    'id_pedido' => null,
                    'observacion_pedido' => null,
                  ]);
              } else {
                CorrecionesOrdenes::where('id_pedido', $pedidoAnterior->id_pedido)
                  ->update([
                    'id_pedido' => null,
                    'observacion_pedido' => null,
                  ]);
              }
              $pedidoAnterior->delete();
            }
          }

          $proveedor = ProveedorMaterial::whereRaw(
            'LOWER(nombre) = ?',
            [strtolower($nuevoLaboratorio)]
          )->first();

          $limpiar = fn($valor) =>
          $valor ? trim(explode('|', $valor)[1] ?? $valor) : null;

          $pedido = Pedido::create([
            'id_proveedor'    => $proveedor?->id,
            'fecha_generado'  => now(),
            'estado'          => 'Realizado',
            'total_ordenes'   => 1,
            'ojo'             => $request->ojo ?? 'ambos',
            'observacion'     => $request->observacion,
            'receta_od'       => $request->receta_od,
            'receta_oi'       => $request->receta_oi,
            'add_od'          => $request->add_od,
            'add_oi'          => $request->add_oi,
            'prisma_od'       => $request->prisma_od,
            'prisma_oi'       => $request->prisma_oi,
            'material'        => (
              ($limpiar($request->tipo_cristal_od) ??
                $limpiar($request->tipo_cristal_oi) ??
                '**')
              . ' / ' .
              ($request->material_od ??
                $request->material_oi ??
                '**')
              . ' / ' .
              ($request->tratamientos_od ??
                $request->tratamientos_oi ??
                '**')
            ),
            'esfera_od'       => $request->esfera_od,
            'esfera_oi'       => $request->esfera_oi,
            'cilindro_od'     => $request->cilindro_od,
            'cilindro_oi'     => $request->cilindro_oi,
            'eje_od'          => $request->eje_od,
            'eje_oi'          => $request->eje_oi,
            'tipo_cristal_od' => $request->tipo_cristal_od,
            'tipo_cristal_oi' => $request->tipo_cristal_oi,
            'material_od'     => $request->material_od,
            'material_oi'     => $request->material_oi,
            'tratamientos_od' => $request->tratamientos_od,
            'tratamientos_oi' => $request->tratamientos_oi,
            'tipo_base_od'    => $request->tipo_base_od,
            'tipo_base_oi'    => $request->tipo_base_oi,
          ]);

          if ($tipo === 'orden') {
            $orden->update([
              'id_pedido'          => $pedido->id_pedido,
              'observacion_pedido' => $request->observacion,
            ]);
          } else {
            $correccion->update([
              'id_pedido'          => $pedido->id_pedido,
              'observacion_pedido' => $request->observacion,
            ]);
          }
        } else {


          $idPedidoActual = $tipo === 'orden'
            ? $orden->id_pedido
            : $correccion->id_pedido;

          if ($idPedidoActual) {

            $pedido = Pedido::find($idPedidoActual);

            if ($pedido) {

              if ($tipo === 'orden') {
                Ordenes::where('id_pedido', $pedido->id_pedido)
                  ->update([
                    'id_pedido'          => null,
                    'observacion_pedido' => null,
                  ]);
              } else {
                CorrecionesOrdenes::where('id_pedido', $pedido->id_pedido)
                  ->update([
                    'id_pedido'          => null,
                    'observacion_pedido' => null,
                  ]);
              }

              $pedido->delete();
            }
          }
        }

        return response()->json([
          'message' => 'Laboratorio actualizado exitosamente.',
          'data'    => $faseOrden,
        ], 200);
      } catch (\Exception $e) {

        Log::error('ERROR updateLaboratorioEnviado', [
          'mensaje' => $e->getMessage(),
          'linea'   => $e->getLine(),
          'archivo' => $e->getFile(),
        ]);

        return response()->json([
          'message' => 'Error al actualizar el laboratorio.',
          'error'   => $e->getMessage(),
        ], 500);
      }
    });
  }

  public function reportesOrdenes(Request $request)
  {
    $limit = $request->input('limit', 10);
    $page = $request->input('page', 1);
    $sortColumn = $request->input('sortColumn', 'created_at_formatted');
    $sortOrder = $request->input('sortOrder', 'asc');
    $search = $request->input('search', '');
    $fecha = $request->input('fecha', '');
    $status = $request->input('status', '');
    $lenteContacto = $request->input('lenteContacto', '');
    $laboratorio = $request->input('laboratorio', '');
    $pagado = $request->input('pagado', '');
    $sucursales = $request->input('sucursales', '');
    $doctor = $request->input('doctor', '');
    $asesor = $request->input('asesor', '');

    $validSortColumns = [
      'id_orden',
      'created_at_formatted',
      'laboratorio',
      'status',
      'lente_contacto',
      'doctor',
      'pagado',
      'nro_orden_id',
      'tipo_cristal_od_codigo',
      'tipo_cristal_oi_codigo'
    ];
    if (!in_array($sortColumn, $validSortColumns)) {
      $sortColumn = 'id_orden';
    }

    $contadorFasesQuery = DB::table('fases_ordenes')
      ->select(
        'ordenes_id',
        DB::raw('COUNT(*) as total_fases'),
        DB::raw('SUM(1) as fases_completadas')
      )
      ->groupBy('ordenes_id');

    $contadorFasesQueryCorrecciones = DB::table('fases_correcciones_ordenes')
      ->select(
        'correccion_ordenes_id',
        DB::raw('COUNT(*) as total_fases'),
        DB::raw('SUM(1) as fases_completadas')
      )
      ->groupBy('correccion_ordenes_id');

    $primeraFaseQuery = DB::table('fases_ordenes as fo')
      ->join('tipos_fases_ordenes as tfo', 'fo.tipo_fase_orden_id', '=', 'tfo.id')
      ->leftJoinSub($contadorFasesQuery, 'contador_fases', 'fo.ordenes_id', '=', 'contador_fases.ordenes_id')
      ->leftJoin('fases_ordenes as fase4', function ($join) {
        $join->on('fo.ordenes_id', '=', 'fase4.ordenes_id')
          ->where('fase4.tipo_fase_orden_id', 4)
          ->where('fase4.status', 1);
      })
      ->select(
        'fo.ordenes_id',
        'fo.laboratorio as laboratorio_primera_fase',
        'fo.observacion as observacion_primera_fase',
        'fo.fecha_fase as fecha_primera_fase',
        'contador_fases.total_fases',
        'contador_fases.fases_completadas',
        DB::raw('DATEDIFF(CURRENT_DATE, fo.fecha_fase) as dias_transcurridos'),
        DB::raw("CASE
        WHEN contador_fases.total_fases = 4
            AND contador_fases.fases_completadas = 4
            AND fase4.ordenes_id IS NOT NULL THEN 'Completado'
        WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) <= 6 THEN 'Ok'
        WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) = 7 THEN 'Advertencia'
        WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) >= 8 THEN 'Critico'
        ELSE 'sin_status'
    END as status_primera_fase"),
        DB::raw('CASE
            WHEN contador_fases.total_fases = 4 THEN 0
            WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) <= 6 THEN 1
            WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) = 7 THEN 2
            WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) >= 8 THEN 3
            ELSE 4
        END as status_weight')

      )
      ->whereRaw('fo.id = (
            SELECT MIN(id)
            FROM fases_ordenes
            WHERE ordenes_id = fo.ordenes_id
            AND tipo_fase_orden_id = 1
        )');
    $ultimaFaseQuery = DB::table('fases_ordenes as fo')
      ->join('tipos_fases_ordenes as tfo', 'fo.tipo_fase_orden_id', '=', 'tfo.id')
      ->select(
        'fo.ordenes_id',
        DB::raw(
          '
          CASE
              WHEN fo.status = 1 THEN
                  CASE
                      WHEN fo.tipo_fase_orden_id IS NULL THEN
                          (SELECT tipo_fase_orden
                           FROM tipos_fases_ordenes
                           ORDER BY id ASC LIMIT 1)
                      WHEN fo.tipo_fase_orden_id = 4 THEN
                          tfo.tipo_fase_orden  -- Mantiene el nombre original de la fase "4"
                      ELSE
                          (SELECT tipo_fase_orden
                           FROM tipos_fases_ordenes
                           WHERE id = fo.tipo_fase_orden_id + 1 LIMIT 1)
                  END
              ELSE
                  tfo.tipo_fase_orden  -- Si el status es 0, mantén la fase actual
          END as fase_actual',
        ),
        'fo.laboratorio as laboratorio_ultima_fase',
        'fo.observacion as observacion_ultima_fase',
        'fo.fecha_fase as fecha_ultima_fase'
      )
      ->whereRaw('fo.id = (
      SELECT MAX(id)
      FROM fases_ordenes
      WHERE ordenes_id = fo.ordenes_id
  )');

    $primeraFaseCorreccionQuery = DB::table('fases_correcciones_ordenes as fo')
      ->join('tipos_fases_ordenes as tfo', 'fo.tipo_fase_correccion_orden_id', '=', 'tfo.id')
      ->leftJoinSub($contadorFasesQueryCorrecciones, 'contador_fases', 'fo.correccion_ordenes_id', '=', 'contador_fases.correccion_ordenes_id')
      ->select(
        'fo.correccion_ordenes_id',
        'fo.laboratorio as laboratorio_primera_fase',
        'fo.observacion as observacion_primera_fase',
        'fo.fecha_fase as fecha_primera_fase',
        'contador_fases.total_fases',
        'contador_fases.fases_completadas',
        DB::raw('DATEDIFF(CURRENT_DATE, fo.fecha_fase) as dias_transcurridos'),
        DB::raw('CASE
                WHEN contador_fases.total_fases = 4 AND contador_fases.fases_completadas = 4 THEN "Completado"
                WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) <= 6 THEN "Ok"
                WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) = 7 THEN "Advertencia"
                WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) >= 8 THEN "Critico"
                ELSE "sin_status"
            END as status_primera_fase')
      )
      ->whereRaw('fo.id = (
        SELECT MIN(id)
        FROM fases_correcciones_ordenes
        WHERE correccion_ordenes_id = fo.correccion_ordenes_id
        AND tipo_fase_correccion_orden_id = 1
    )');

    $ultimaFaseCorreccionQuery = DB::table('fases_correcciones_ordenes as fo')
      ->join('tipos_fases_ordenes as tfo', 'fo.tipo_fase_correccion_orden_id', '=', 'tfo.id')
      ->select(
        'fo.correccion_ordenes_id',
        DB::raw(
          '
            CASE
                WHEN fo.status = 1 THEN
                    CASE
                        WHEN fo.tipo_fase_correccion_orden_id IS NULL THEN
                            (SELECT tipo_fase_orden FROM tipos_fases_ordenes ORDER BY id ASC LIMIT 1)
                        WHEN fo.tipo_fase_correccion_orden_id = 4 THEN
                            tfo.tipo_fase_orden
                        ELSE
                            (SELECT tipo_fase_orden FROM tipos_fases_ordenes WHERE id = fo.tipo_fase_correccion_orden_id + 1 LIMIT 1)
                    END
                ELSE
                    tfo.tipo_fase_orden
            END as fase_actual'
        ),
        'fo.laboratorio as laboratorio_ultima_fase',
        'fo.observacion as observacion_ultima_fase',
        'fo.fecha_fase as fecha_ultima_fase'
      )
      ->whereRaw('fo.id = (
        SELECT MAX(id)
        FROM fases_correcciones_ordenes
        WHERE correccion_ordenes_id = fo.correccion_ordenes_id
    )');

    $ordenes = Ordenes::with([
      'paciente:id_paciente,nombres,celular,apellidos',
      'sucursal:id_sucursal,nombre',
      'correciones' => function ($query) use ($primeraFaseCorreccionQuery, $ultimaFaseCorreccionQuery) {
        $query->select(
          'correciones_ordenes.*',
          'usuarios.nombre as elaborado_por_nombre',
          'ordenes.nro_orden_id',
          'ordenes.lente_contacto',
          'sucursales.nombre as nombre_sucursal',
          'primeras_fases.laboratorio_primera_fase as laboratorio',
          'primeras_fases.observacion_primera_fase as observacion',
          'primeras_fases.fecha_primera_fase as fecha_fase',
          'primeras_fases.status_primera_fase as status',
          'primeras_fases.dias_transcurridos',
          'primeras_fases.total_fases',
          DB::raw("CASE WHEN ordenes.pagado = 1 THEN 'Sí' ELSE 'No' END AS pagado_nombre"),
          DB::raw('SUBSTRING_INDEX(correciones_ordenes.tipo_cristal_od, " | ", 1) as tipo_cristal_od_codigo'),
          DB::raw('SUBSTRING_INDEX(correciones_ordenes.tipo_cristal_oi, " | ", 1) as tipo_cristal_oi_codigo'),
          DB::raw('CASE WHEN ultimas_fases.fase_actual IS NULL THEN "Nuevo" ELSE ultimas_fases.fase_actual END as fase_actual'),
          DB::raw("CONCAT(
                ordenes.nro_orden_id,
                '-C',
                ROW_NUMBER() OVER (PARTITION BY correciones_ordenes.ordenes_id ORDER BY correciones_ordenes.created_at)
            ) as correcion_format")
        )
          ->join('ordenes', 'correciones_ordenes.ordenes_id', '=', 'ordenes.id_orden')
          ->join('sucursales', 'ordenes.id_sucursal', '=', 'sucursales.id_sucursal')
          ->join('usuarios', 'correciones_ordenes.elaborado_por', '=', 'usuarios.id_usuario')
          ->leftJoinSub($primeraFaseCorreccionQuery, 'primeras_fases', 'correciones_ordenes.id', '=', 'primeras_fases.correccion_ordenes_id')
          ->leftJoinSub($ultimaFaseCorreccionQuery, 'ultimas_fases', 'correciones_ordenes.id', '=', 'ultimas_fases.correccion_ordenes_id');
      }
    ])
      ->leftJoin('usuarios', 'ordenes.elaborado_por', '=', 'usuarios.id_usuario')
      ->leftJoinSub($primeraFaseQuery, 'primeras_fases', 'ordenes.id_orden', '=', 'primeras_fases.ordenes_id')
      ->leftJoinSub($ultimaFaseQuery, 'ultimas_fases', 'ordenes.id_orden', '=', 'ultimas_fases.ordenes_id')
      ->select(
        'ordenes.id_orden',
        'ordenes.nro_orden',
        'ordenes.id_paciente',
        'ordenes.id_sucursal',
        'ordenes.nro_orden_id',
        'ordenes.pagado',
        'ordenes.doctor',
        'ordenes.lente_contacto',
        'ordenes.tipo_cristal_od',
        'ordenes.tipo_cristal_oi',
        'primeras_fases.status_primera_fase as status',
        'usuarios.nombre as elaborado_por_nombre',
        DB::raw('SUBSTRING_INDEX(ordenes.tipo_cristal_od, " | ", 1) as tipo_cristal_od_codigo'),
        DB::raw('SUBSTRING_INDEX(ordenes.tipo_cristal_oi, " | ", 1) as tipo_cristal_oi_codigo'),
        DB::raw('COALESCE(primeras_fases.laboratorio_primera_fase, "") as laboratorio'),
        DB::raw('CASE WHEN ultimas_fases.fase_actual IS NULL THEN "Nuevo" ELSE ultimas_fases.fase_actual END as fase_actual'),
        DB::raw("CASE WHEN pagado = 1 THEN 'Sí' ELSE 'No' END AS pagado_nombre"),
        DB::raw("DATE_FORMAT(ordenes.created_at, '%d-%m-%Y') as created_at_formatted")
      );

    if (!empty($search)) {
      $ordenes->where(function ($query) use ($search) {
        $query->where('ordenes.id_orden', 'like', "%{$search}%")
          ->orWhere('usuarios.nombre', 'like', "%{$search}%")
          ->orWhere('ordenes.nro_orden_id', 'like', "%{$search}%")
          ->orWhere('ordenes.doctor', 'like', "%{$search}%")
          ->orWhere('ordenes.created_at', 'like', "%{$search}%")
          ->orWhere('ordenes.pagado', 'like', "%{$search}%")
          ->orWhere(DB::raw('SUBSTRING_INDEX(ordenes.tipo_cristal_od, " | ", 1)'), 'like', "%{$search}%")
          ->orWhere(DB::raw('SUBSTRING_INDEX(ordenes.tipo_cristal_oi, " | ", 1)'), 'like', "%{$search}%");
      });
    }
    if (!empty($fecha)) {
      $dates = explode(' - ', $fecha);
      if (count($dates) === 2) {
        $startDate = $dates[0];
        $endDate = $dates[1];
        $ordenes->whereBetween('ordenes.created_at', [$startDate, $endDate]);
      }
    }

    if ($status !== '') {
      // Validate status input
      $validStatuses = ['Ok', 'Advertencia', 'Critico', 'Completado', 'null'];

      if (in_array($status, $validStatuses)) {
        if ($status === 'null') {
          // When status is 'null', filter for orders without a status
          $ordenes->whereNull('primeras_fases.status_primera_fase');
        } else {
          // Filter for specific status
          $ordenes->where('primeras_fases.status_primera_fase', $status);
        }
      }
    }

    if (!empty($sucursales)) {
      $ordenes->where('ordenes.id_sucursal', $sucursales);
    }

    if (!empty($doctor)) {
      $ordenes->where('ordenes.doctor', $doctor);
    }

    if (!empty($asesor)) {
      $ordenes->where('usuarios.nombre', $asesor);
    }

    if ($laboratorio !== '') {
      // Validar valores permitidos para laboratorio
      $validLaboratorios = ['Ping', 'Optilab', 'Centilab', 'Vista Pro', 'Haseth J&J', 'Alcon', 'B+L', 'Medichub'];

      if (in_array($laboratorio, $validLaboratorios)) {
        // Filtrar por laboratorio específico
        $ordenes->where('primeras_fases.laboratorio_primera_fase', $laboratorio);
      } elseif ($laboratorio === 'null') {
        // Filtrar por órdenes que no tienen laboratorio (NULL)
        $ordenes->whereNull('primeras_fases.laboratorio_primera_fase');
      }
    }

    if ($lenteContacto !== '') {
      // Convert to boolean for strict comparison
      $lenteContactoValue = filter_var($lenteContacto, FILTER_VALIDATE_BOOLEAN);

      if ($lenteContacto === '1' || $lenteContacto === true) {
        // Only show lente de contacto orders
        $ordenes->where('ordenes.lente_contacto', true);
      } elseif ($lenteContacto === '0' || $lenteContacto === false) {
        // Only show non-lente de contacto orders
        $ordenes->where('ordenes.lente_contacto', false);
      }
      // If empty string, show all orders (no filter applied)
    }

    if ($pagado !== '') {
      if ($pagado === '1') {
        $ordenes->where('ordenes.pagado', '1');
      } elseif ($pagado === '0') {
        $ordenes->where('ordenes.pagado', '0');
      } elseif ($pagado === '2') {
        $ordenes->where('ordenes.pagado', '2');
      }
    }

    $dataexport = $ordenes->orderBy($sortColumn, $sortOrder)->get();


    $paginatedData = $ordenes->orderBy($sortColumn, $sortOrder)
      ->paginate($limit, ['*'], 'page', $page);

    return response()->json([
      'data' => $paginatedData->items(),
      'meta' => [
        'page' => $paginatedData->currentPage(),
        'limit' => $paginatedData->perPage(),
        'total' => $paginatedData->total(),
      ],
      'export' => [
        'dataexport' => $dataexport
      ],
      'respuesta' => true,
      'status' => [
        'code' => 200,
        'message' => 'Órdenes retrieved successfully',
      ],
      'mensaje' => 'Órdenes obtenidas correctamente',
    ], 200);
  }
  public function reportesOrdenes2(Request $request)
  {
    $limit = $request->input('limit', 10);
    $page = $request->input('page', 1);
    $sortColumn = $request->input('sortColumn', 'created_at_formatted');
    $sortOrder = $request->input('sortOrder', 'asc');
    $search = $request->input('search', '');
    $fecha = $request->input('fecha', '');
    $status = $request->input('status', '');
    $lenteContacto = $request->input('lenteContacto', '');
    $laboratorio = $request->input('laboratorio', '');
    $pagado = $request->input('pagado', '');
    $sucursales = $request->input('sucursales', '');
    $doctor = $request->input('doctor', '');
    $asesor = $request->input('asesor', '');

    $validSortColumns = [
      'id_orden',
      'created_at_formatted',
      'laboratorio',
      'status',
      'lente_contacto',
      'doctor',
      'pagado',
      'nro_orden_id',
      'tipo_cristal_od_codigo',
      'tipo_cristal_oi_codigo'
    ];
    if (!in_array($sortColumn, $validSortColumns)) {
      $sortColumn = 'id_orden';
    }

    $contadorFasesQuery = DB::table('fases_ordenes')
      ->select(
        'ordenes_id',
        DB::raw('COUNT(*) as total_fases'),
        DB::raw('SUM(1) as fases_completadas')
      )
      ->groupBy('ordenes_id');

    $contadorFasesQueryCorrecciones = DB::table('fases_correcciones_ordenes')
      ->select(
        'correccion_ordenes_id',
        DB::raw('COUNT(*) as total_fases'),
        DB::raw('SUM(1) as fases_completadas')
      )
      ->groupBy('correccion_ordenes_id');

    $primeraFaseQuery = DB::table('fases_ordenes as fo')
      ->join('tipos_fases_ordenes as tfo', 'fo.tipo_fase_orden_id', '=', 'tfo.id')
      ->leftJoinSub($contadorFasesQuery, 'contador_fases', 'fo.ordenes_id', '=', 'contador_fases.ordenes_id')
      ->leftJoin('fases_ordenes as fase4', function ($join) {
        $join->on('fo.ordenes_id', '=', 'fase4.ordenes_id')
          ->where('fase4.tipo_fase_orden_id', 4)
          ->where('fase4.status', 1);
      })
      ->select(
        'fo.ordenes_id',
        'fo.laboratorio as laboratorio_primera_fase',
        'fo.observacion as observacion_primera_fase',
        'fo.fecha_fase as fecha_primera_fase',
        'contador_fases.total_fases',
        'contador_fases.fases_completadas',
        DB::raw('DATEDIFF(CURRENT_DATE, fo.fecha_fase) as dias_transcurridos'),
        DB::raw("CASE
        WHEN contador_fases.total_fases = 4
            AND contador_fases.fases_completadas = 4
            AND fase4.ordenes_id IS NOT NULL THEN 'Completado'
        WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) <= 6 THEN 'Ok'
        WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) = 7 THEN 'Advertencia'
        WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) >= 8 THEN 'Critico'
        ELSE 'sin_status'
    END as status_primera_fase"),
        DB::raw('CASE
            WHEN contador_fases.total_fases = 4 THEN 0
            WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) <= 6 THEN 1
            WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) = 7 THEN 2
            WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) >= 8 THEN 3
            ELSE 4
        END as status_weight')

      )
      ->whereRaw('fo.id = (
            SELECT MIN(id)
            FROM fases_ordenes
            WHERE ordenes_id = fo.ordenes_id
            AND tipo_fase_orden_id = 1
        )');
    $ultimaFaseQuery = DB::table('fases_ordenes as fo')
      ->join('tipos_fases_ordenes as tfo', 'fo.tipo_fase_orden_id', '=', 'tfo.id')
      ->select(
        'fo.ordenes_id',
        DB::raw(
          '
          CASE
              WHEN fo.status = 1 THEN
                  CASE
                      WHEN fo.tipo_fase_orden_id IS NULL THEN
                          (SELECT tipo_fase_orden
                           FROM tipos_fases_ordenes
                           ORDER BY id ASC LIMIT 1)
                      WHEN fo.tipo_fase_orden_id = 4 THEN
                          tfo.tipo_fase_orden  -- Mantiene el nombre original de la fase "4"
                      ELSE
                          (SELECT tipo_fase_orden
                           FROM tipos_fases_ordenes
                           WHERE id = fo.tipo_fase_orden_id + 1 LIMIT 1)
                  END
              ELSE
                  tfo.tipo_fase_orden  -- Si el status es 0, mantén la fase actual
          END as fase_actual',
        ),
        'fo.laboratorio as laboratorio_ultima_fase',
        'fo.observacion as observacion_ultima_fase',
        'fo.fecha_fase as fecha_ultima_fase'
      )
      ->whereRaw('fo.id = (
      SELECT MAX(id)
      FROM fases_ordenes
      WHERE ordenes_id = fo.ordenes_id
  )');

    $primeraFaseCorreccionQuery = DB::table('fases_correcciones_ordenes as fo')
      ->join('tipos_fases_ordenes as tfo', 'fo.tipo_fase_correccion_orden_id', '=', 'tfo.id')
      ->leftJoinSub($contadorFasesQueryCorrecciones, 'contador_fases', 'fo.correccion_ordenes_id', '=', 'contador_fases.correccion_ordenes_id')
      ->select(
        'fo.correccion_ordenes_id',
        'fo.laboratorio as laboratorio_primera_fase',
        'fo.observacion as observacion_primera_fase',
        'fo.fecha_fase as fecha_primera_fase',
        'contador_fases.total_fases',
        'contador_fases.fases_completadas',
        DB::raw('DATEDIFF(CURRENT_DATE, fo.fecha_fase) as dias_transcurridos'),
        DB::raw('CASE
                WHEN contador_fases.total_fases = 4 AND contador_fases.fases_completadas = 4 THEN "Completado"
                WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) <= 6 THEN "Ok"
                WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) = 7 THEN "Advertencia"
                WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) >= 8 THEN "Critico"
                ELSE "sin_status"
            END as status_primera_fase')
      )
      ->whereRaw('fo.id = (
        SELECT MIN(id)
        FROM fases_correcciones_ordenes
        WHERE correccion_ordenes_id = fo.correccion_ordenes_id
        AND tipo_fase_correccion_orden_id = 1
    )');

    $ultimaFaseCorreccionQuery = DB::table('fases_correcciones_ordenes as fo')
      ->join('tipos_fases_ordenes as tfo', 'fo.tipo_fase_correccion_orden_id', '=', 'tfo.id')
      ->select(
        'fo.correccion_ordenes_id',
        DB::raw(
          '
            CASE
                WHEN fo.status = 1 THEN
                    CASE
                        WHEN fo.tipo_fase_correccion_orden_id IS NULL THEN
                            (SELECT tipo_fase_orden FROM tipos_fases_ordenes ORDER BY id ASC LIMIT 1)
                        WHEN fo.tipo_fase_correccion_orden_id = 4 THEN
                            tfo.tipo_fase_orden
                        ELSE
                            (SELECT tipo_fase_orden FROM tipos_fases_ordenes WHERE id = fo.tipo_fase_correccion_orden_id + 1 LIMIT 1)
                    END
                ELSE
                    tfo.tipo_fase_orden
            END as fase_actual'
        ),
        'fo.laboratorio as laboratorio_ultima_fase',
        'fo.observacion as observacion_ultima_fase',
        'fo.fecha_fase as fecha_ultima_fase'
      )
      ->whereRaw('fo.id = (
        SELECT MAX(id)
        FROM fases_correcciones_ordenes
        WHERE correccion_ordenes_id = fo.correccion_ordenes_id
    )');

    $ordenes = Ordenes::with([
      'paciente:id_paciente,nombres,celular,apellidos',
      'sucursal:id_sucursal,nombre',
      'correciones' => function ($query) use ($primeraFaseCorreccionQuery, $ultimaFaseCorreccionQuery) {
        $query->select(
          'correciones_ordenes.*',
          'usuarios.nombre as elaborado_por_nombre',
          'ordenes.nro_orden_id',
          'ordenes.lente_contacto',
          'sucursales.nombre as nombre_sucursal',
          'primeras_fases.laboratorio_primera_fase as laboratorio',
          'primeras_fases.observacion_primera_fase as observacion',
          'primeras_fases.fecha_primera_fase as fecha_fase',
          'primeras_fases.status_primera_fase as status',
          'primeras_fases.dias_transcurridos',
          'primeras_fases.total_fases',
          DB::raw("CASE WHEN ordenes.pagado = 1 THEN 'Sí' ELSE 'No' END AS pagado_nombre"),
          DB::raw('SUBSTRING_INDEX(correciones_ordenes.tipo_cristal_od, " | ", 1) as tipo_cristal_od_codigo'),
          DB::raw('SUBSTRING_INDEX(correciones_ordenes.tipo_cristal_oi, " | ", 1) as tipo_cristal_oi_codigo'),
          DB::raw('CASE WHEN ultimas_fases.fase_actual IS NULL THEN "Nuevo" ELSE ultimas_fases.fase_actual END as fase_actual'),
          DB::raw("CONCAT(
                ordenes.nro_orden_id,
                '-C',
                ROW_NUMBER() OVER (PARTITION BY correciones_ordenes.ordenes_id ORDER BY correciones_ordenes.created_at)
            ) as correcion_format")
        )
          ->join('ordenes', 'correciones_ordenes.ordenes_id', '=', 'ordenes.id_orden')
          ->join('sucursales', 'ordenes.id_sucursal', '=', 'sucursales.id_sucursal')
          ->join('usuarios', 'correciones_ordenes.elaborado_por', '=', 'usuarios.id_usuario')
          ->leftJoinSub($primeraFaseCorreccionQuery, 'primeras_fases', 'correciones_ordenes.id', '=', 'primeras_fases.correccion_ordenes_id')
          ->leftJoinSub($ultimaFaseCorreccionQuery, 'ultimas_fases', 'correciones_ordenes.id', '=', 'ultimas_fases.correccion_ordenes_id');
      }
    ])
      ->leftJoin('usuarios', 'ordenes.elaborado_por', '=', 'usuarios.id_usuario')
      ->leftJoinSub($primeraFaseQuery, 'primeras_fases', 'ordenes.id_orden', '=', 'primeras_fases.ordenes_id')
      ->leftJoinSub($ultimaFaseQuery, 'ultimas_fases', 'ordenes.id_orden', '=', 'ultimas_fases.ordenes_id')
      ->select(
        'ordenes.id_orden',
        'ordenes.nro_orden',
        'ordenes.id_paciente',
        'ordenes.id_sucursal',
        'ordenes.nro_orden_id',
        'ordenes.pagado',
        'ordenes.doctor',
        'ordenes.lente_contacto',
        'ordenes.tipo_cristal_od',
        'ordenes.tipo_cristal_oi',
        'primeras_fases.status_primera_fase as status',
        'usuarios.nombre as elaborado_por_nombre',
        DB::raw('SUBSTRING_INDEX(ordenes.tipo_cristal_od, " | ", 1) as tipo_cristal_od_codigo'),
        DB::raw('SUBSTRING_INDEX(ordenes.tipo_cristal_oi, " | ", 1) as tipo_cristal_oi_codigo'),
        DB::raw('COALESCE(primeras_fases.laboratorio_primera_fase, "") as laboratorio'),
        DB::raw('CASE WHEN ultimas_fases.fase_actual IS NULL THEN "Nuevo" ELSE ultimas_fases.fase_actual END as fase_actual'),
        DB::raw("CASE WHEN pagado = 1 THEN 'Sí' ELSE 'No' END AS pagado_nombre"),
        DB::raw("DATE_FORMAT(ordenes.created_at, '%d-%m-%Y') as created_at_formatted")
      );

    if (!empty($search)) {
      $ordenes->where(function ($query) use ($search) {
        $query->where('ordenes.id_orden', 'like', "%{$search}%")
          ->orWhere('usuarios.nombre', 'like', "%{$search}%")
          ->orWhere('ordenes.nro_orden_id', 'like', "%{$search}%")
          ->orWhere('ordenes.doctor', 'like', "%{$search}%")
          ->orWhere('ordenes.created_at', 'like', "%{$search}%")
          ->orWhere('ordenes.pagado', 'like', "%{$search}%")
          ->orWhere(DB::raw('SUBSTRING_INDEX(ordenes.tipo_cristal_od, " | ", 1)'), 'like', "%{$search}%")
          ->orWhere(DB::raw('SUBSTRING_INDEX(ordenes.tipo_cristal_oi, " | ", 1)'), 'like', "%{$search}%");
      });
    }
    if (!empty($fecha)) {
      $dates = explode(' - ', $fecha);
      if (count($dates) === 2) {
        $startDate = $dates[0];
        $endDate = $dates[1];
        $ordenes->whereBetween('ordenes.created_at', [$startDate, $endDate]);
      }
    }

    if ($status !== '') {
      // Validate status input
      $validStatuses = ['Ok', 'Advertencia', 'Critico', 'Completado', 'null'];

      if (in_array($status, $validStatuses)) {
        if ($status === 'null') {
          // When status is 'null', filter for orders without a status
          $ordenes->whereNull('primeras_fases.status_primera_fase');
        } else {
          // Filter for specific status
          $ordenes->where('primeras_fases.status_primera_fase', $status);
        }
      }
    }

    if (!empty($sucursales)) {
      $ordenes->where('ordenes.id_sucursal', $sucursales);
    }

    if (!empty($doctor)) {
      $ordenes->where('ordenes.doctor', $doctor);
    }

    if (!empty($asesor)) {
      $ordenes->where('usuarios.nombre', $asesor);
    }

    if ($laboratorio !== '') {
      // Validar valores permitidos para laboratorio
      $validLaboratorios = ['Ping', 'Optilab', 'Centilab', 'Vista Pro', 'Haseth J&J', 'Alcon', 'B+L', 'Medichub'];

      if (in_array($laboratorio, $validLaboratorios)) {
        // Filtrar por laboratorio específico
        $ordenes->where('primeras_fases.laboratorio_primera_fase', $laboratorio);
      } elseif ($laboratorio === 'null') {
        // Filtrar por órdenes que no tienen laboratorio (NULL)
        $ordenes->whereNull('primeras_fases.laboratorio_primera_fase');
      }
    }

    if ($lenteContacto !== '') {
      // Convert to boolean for strict comparison
      $lenteContactoValue = filter_var($lenteContacto, FILTER_VALIDATE_BOOLEAN);

      if ($lenteContacto === '1' || $lenteContacto === true) {
        // Only show lente de contacto orders
        $ordenes->where('ordenes.lente_contacto', true);
      } elseif ($lenteContacto === '0' || $lenteContacto === false) {
        // Only show non-lente de contacto orders
        $ordenes->where('ordenes.lente_contacto', false);
      }
      // If empty string, show all orders (no filter applied)
    }

    if ($pagado !== '') {
      if ($pagado === '1') {
        $ordenes->where('ordenes.pagado', '1');
      } elseif ($pagado === '0') {
        $ordenes->where('ordenes.pagado', '0');
      } elseif ($pagado === '2') {
        $ordenes->where('ordenes.pagado', '2');
      }
    }

    $dataexport = $ordenes->orderBy($sortColumn, $sortOrder)->get();


    $paginatedData = $ordenes->orderBy($sortColumn, $sortOrder)
      ->paginate($limit, ['*'], 'page', $page);

    return response()->json([
      'data' => $paginatedData->items(),
      'meta' => [
        'page' => $paginatedData->currentPage(),
        'limit' => $paginatedData->perPage(),
        'total' => $paginatedData->total(),
      ],
      'export' => [
        'dataexport' => $dataexport
      ],
      'respuesta' => true,
      'status' => [
        'code' => 200,
        'message' => 'Órdenes retrieved successfully',
      ],
      'mensaje' => 'Órdenes obtenidas correctamente',
    ], 200);
  }

  public function reporteOrdenes(Request $request)
  {
    $search = $request->input('search', '');
    $limit = $request->input('limit', 20);
    $page = (int) $request->input('page', 1);
    $sortColumn = $request->input('sortColumn', 'id_orden');
    $sortOrder = $request->input('sortOrder', 'asc');
    $fecha = $request->input('fecha', '');

    $validColumns = ['id_orden', 'nro_orden_id', 'created_at', 'paciente', 'sucursal'];
    if (!in_array($sortColumn, $validColumns)) {
      $sortColumn = 'id_orden';
    }
    $sortOrder = $sortOrder === 'desc' ? 'desc' : 'asc';

    $query = Ordenes::with([
      'paciente:id_paciente,nombres,celular,apellidos,doctor',
      'sucursal:id_sucursal,nombre,ubicacion,ubicacion_maps',
      'fasesOrdenes.tipoFaseOrden',
      'fasesOrdenes.usuario',
      'correciones'
    ]);

    if (!empty($search)) {
      $query->where(function ($q) use ($search) {
        $q->where('id_orden', 'like', "%$search%")
          ->orWhere('nro_orden_id', 'like', "%$search%")
          ->orWhere('created_at', 'like', "%$search%")
          ->orWhereHas('paciente', function ($q) use ($search) {
            $q->whereRaw("REPLACE(TRIM(CONCAT(nombres, ' ', apellidos)), '  ', ' ') LIKE ?", ["%$search%"])
              ->orWhereRaw("REPLACE(TRIM(CONCAT(apellidos, ' ', nombres)), '  ', ' ') LIKE ?", ["%$search%"])
              ->orWhere('celular', 'like', "%$search%");
          })
          ->orWhereHas('sucursal', function ($q) use ($search) {
            $q->where('nombre', 'like', "%$search%");
          });
      });
    }

    if (!empty($fecha)) {
      $fechas = explode(' - ', $fecha);
      if (count($fechas) === 2) {
        $fechaInicio = trim($fechas[0]);
        $fechaFin = trim($fechas[1]);

        if (strtotime($fechaInicio) && strtotime($fechaFin)) {
          $query->whereBetween('created_at', [$fechaInicio . ' 00:00:00', $fechaFin . ' 23:59:59']);
        }
      }
    }

    $ordenes = $query->orderBy($sortColumn, $sortOrder)->get();

    $estadisticas = [
      'estados' => [
        'Completado' => 0,
        'OK' => 0,
        'Advertencia' => 0,
        'Crítico' => 0,
        'Sin estado' => 0,
      ],
      'lentes' => [
        'contacto' => 0,
        'normales' => 0,
      ],
      'laboratorios' => [],
      'pagos' => [
        'Pagado' => 0,
        'Cortesía' => 0,
        'Abonado' => 0
      ],
      'doctores' => [],
      'sucursales' => [],
      'asesores' => []
    ];

    $ordenes = $ordenes->map(function ($orden) use (&$estadisticas) {
      $ultimaFase = $orden->fasesOrdenes->sortByDesc('tipo_fase_orden_id')->first();

      $estado = 'Sin estado';

      if (!$ultimaFase) {
      } else {
        $diasDiferencia = now()->diffInDays($ultimaFase->fecha_fase);

        if ($ultimaFase->tipo_fase_orden_id == 4) {
          $estado = 'Completado';
        } elseif ($diasDiferencia <= 6) {
          $estado = 'OK';
        } elseif ($diasDiferencia == 7) {
          $estado = 'Advertencia';
        } else {
          $estado = 'Crítico';
        }
      }

      $estadisticas['estados'][$estado]++;

      $doctor = $orden->paciente->doctor ?? 'Desconocido';
      if (!isset($estadisticas['doctores'][$doctor])) {
        $estadisticas['doctores'][$doctor] = 0;
      }
      $estadisticas['doctores'][$doctor]++;

      if ($orden->lente_contacto == 1) {
        $estadisticas['lentes']['contacto']++;
      } else {
        $estadisticas['lentes']['normales']++;
      }

      $laboratorio = $orden->fasesOrdenes->whereNotNull('laboratorio')->pluck('laboratorio')->first();
      if ($laboratorio) {
        if (!isset($estadisticas['laboratorios'][$laboratorio])) {
          $estadisticas['laboratorios'][$laboratorio] = 0;
        }
        $estadisticas['laboratorios'][$laboratorio]++;
      }

      $estadoPago = 'Desconocido';
      if ($orden->pagado == 1) {
        $estadoPago = 'Pagado';
        $estadisticas['pagos']['Pagado']++;
      } elseif ($orden->pagado == 0) {
        $estadoPago = 'Cortesía';
        $estadisticas['pagos']['Cortesía']++;
      } elseif ($orden->pagado == 2) {
        $estadoPago = 'Abonado';
        $estadisticas['pagos']['Abonado']++;
      }

      $doctor = $orden->paciente->doctor ?? 'Desconocido';
      if (!isset($estadisticas['doctores'][$doctor])) {
        $estadisticas['doctores'][$doctor] = 0;
      }
      $estadisticas['doctores'][$doctor]++;

      $sucursal = $orden->sucursal->nombre ?? 'Desconocido';
      if (!isset($estadisticas['sucursales'][$sucursal])) {
        $estadisticas['sucursales'][$sucursal] = 0;
      }
      $estadisticas['sucursales'][$sucursal]++;

      $asesor = $ultimaFase->usuario->nombre ?? 'Desconocido';
      if (!isset($estadisticas['asesores'][$asesor])) {
        $estadisticas['asesores'][$asesor] = 0;
      }
      $estadisticas['asesores'][$asesor]++;


      $correcciones = $orden->correciones->map(function ($correccion) {

        $ultimaFase = $correccion->faseCorreccionOrden->sortByDesc('tipo_fase_correccion_orden_id')->first();
        $estado = 'Sin estado';

        $estadoPago = 'Desconocido';
        if ($correccion->orden->pagado == 1) {
          $estadoPago = 'Pagado';
        } elseif ($correccion->orden->pagado == 0) {
          $estadoPago = 'Cortesía';
        } elseif ($correccion->orden->pagado == 2) {
          $estadoPago = 'Abonado';
        }


        if (!$ultimaFase) {
          $siguienteFase = "Nuevo";
        } else {
          $diasDiferencia = now()->diffInDays($ultimaFase->fecha_fase);

          if ($ultimaFase->tipo_fase_correccion_orden_id == 4) {
            $estado = 'Completado';
          } elseif ($diasDiferencia <= 6) {
            $estado = 'OK';
          } elseif ($diasDiferencia == 7) {
            $estado = 'Advertencia';
          } else {
            $estado = 'Crítico';
          }

          if ($ultimaFase->tipo_fase_correccion_orden_id == 4) {
            $siguienteFase = "Retirado";
          } elseif ($ultimaFase->tipo_fase_correccion_orden_id == 3) {
            $siguienteFase = "Listo";
          } elseif ($ultimaFase->tipo_fase_correccion_orden_id == 1 && $ultimaFase->status == 0) {
            $siguienteFase = "Nuevo";
          } else {
            $nuevoTipoFase = ($ultimaFase->status == 1 && $ultimaFase->tipo_fase_correccion_orden_id < 3)
              ? $ultimaFase->tipo_fase_correccion_orden_id + 1
              : $ultimaFase->tipo_fase_correccion_orden_id;

            $siguienteFase = TiposFasesOrdenes::where('id', $nuevoTipoFase)
              ->value('tipo_fase_orden') ?? "Finalizado";
          }
        }
        return [
          'id_correccion' => $correccion->id,
          'sucursal' => $correccion->orden->sucursal->nombre,
          'doctor' => $correccion->doctor,
          'asesor' => $ultimaFase->usuario->nombre ?? null,
          'fecha' => $correccion->created_at ? Carbon::parse($correccion->created_at)->format('d-m-Y') : null,
          'laboratorio' => $correccion->faseCorreccionOrden->whereNotNull('laboratorio')->pluck('laboratorio')->first(),
          'lente_contacto' => $correccion->orden->lente_contacto,
          'codigo_cristal' => $correccion->codigo_cristal,
          'nro_orden_id' => $correccion->orden->nro_orden_id,
          'pagado' => $estadoPago,
          'estado' => $estado
        ];
      });
      return [
        'id_orden' => $orden->id_orden,
        'lente_contacto' => $orden->lente_contacto,
        'codigo_cristal' => $orden->codigo_cristal,
        'estado' => $estado,
        'created_at' => $orden->created_at ? Carbon::parse($orden->created_at)->format('d-m-Y') : null,
        'nro_orden_id' => $orden->nro_orden_id,
        'pagado' => $estadoPago,
        'sucursal' => $orden->sucursal->nombre,
        'doctor' => $orden->doctor,
        'asesor' => $ultimaFase->usuario->nombre ?? null,
        'laboratorio' => $orden->fasesOrdenes->whereNotNull('laboratorio')->pluck('laboratorio')->first() ?? null,
        'correcciones' => $correcciones
      ];
    });

    $total = $ordenes->count();
    $ordenesPaginadas = $ordenes->slice(($page - 1) * $limit, $limit)->values();

    return response()->json([
      'data' => $ordenesPaginadas,
      'meta' => [
        'total' => $total,
        'limit' => $limit,
        'page' => $page,
        'last_page' => ceil($total / $limit),
        'sortColumn' => $sortColumn,
        'sortOrder' => $sortOrder,
        'search' => $search
      ],
      'estadisticas' => $estadisticas,
      'export' => [
        'dataexport' => $ordenes
      ]
    ]);
  }

  public function ordenesDelPaciente(Request $request, $id_paciente)
  {
    $pacienteExists = DB::table('pacientes')
      ->where('id_paciente', $id_paciente)
      ->exists();

    if (!$pacienteExists) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Paciente no encontrado',
        'status' => [
          'code' => 404,
          'message' => 'Patient not found'
        ]
      ], 404);
    }

    $ordenes = Ordenes::with([
      'paciente:id_paciente,nombres,celular,apellidos',
      'sucursal:id_sucursal,nombre,ubicacion_maps',
      'correciones.faseCorreccionOrden.tipoFaseCorreccionOrden',
      'correciones.faseCorreccionOrden.usuario',
    ])
      ->select('ordenes.*')
      ->join('usuarios', 'ordenes.elaborado_por', '=', 'usuarios.id_usuario')
      ->where('ordenes.id_paciente', $id_paciente);


    $nroOrdenId = $request->query('nro_orden_id');
    if (!empty($nroOrdenId)) {
      $ordenes->where('ordenes.nro_orden_id', $nroOrdenId);
    }

    if ($request->has('cancelada')) {
      $cancelada = filter_var($request->query('cancelada'), FILTER_VALIDATE_BOOLEAN);
      $ordenes->where('ordenes.cancelada', $cancelada);
    }

    $limit = $request->input('limit');
    $page = $request->input('page');
    $sortColumn = $request->input('sortColumn');
    $sortOrder = $request->input('sortOrder', 'desc');

    $buildRows = function ($orden) {
      Log::info([
        'attributes' => $orden->getAttributes(),
        'relations' => array_keys($orden->getRelations()),
        'relationLoaded' => $orden->relationLoaded('sucursal'),
        'sucursal_relation' => $orden->getRelation('sucursal'),
      ]);
      $rows = [];
      $rows[] = $orden;
      Log::info('Sucursal de la orden', [
        'id_orden' => $orden->id_orden,
        'id_sucursal' => $orden->id_sucursal,
        'sucursal' => $orden->sucursal,
      ]);
      foreach ($orden->correciones as $index => $correccion) {
        $numero = $index + 1;
        $correccion->id_orden_padre = $orden->id_orden;
        $correccion->es_correccion = true;
        $correccion->nro_orden_id = $orden->nro_orden_id . '-C' . $numero;
        $correccion->paciente = $orden->paciente;
        $correccion->sucursal = $orden->sucursal;
        $correccion->cancelada = $orden->cancelada;
        $correccion->pagado = $orden->pagado;

        $rows[] = $correccion;
      }

      return $rows;
    };

    if ($limit && $page) {

      $validSortColumns = ['id_orden', 'created_at', 'nro_orden', 'nro_orden_id'];

      if (!in_array($sortColumn, $validSortColumns)) {
        $sortColumn = 'created_at';
      }

      $paginatedData = $ordenes
        ->orderBy($sortColumn, $sortOrder)
        ->paginate($limit, ['*'], 'page', $page);

      $data = collect($paginatedData->items())
        ->flatMap($buildRows)
        ->values();

      return response()->json([
        'data' => $data,
        'meta' => [
          'page' => $paginatedData->currentPage(),
          'limit' => (int) $paginatedData->perPage(),
          'total' => $paginatedData->total(),
        ],
        'respuesta' => true,
        'status' => [
          'code' => 200,
          'message' => 'Patient orders retrieved successfully',
        ],
        'mensaje' => 'Órdenes del paciente obtenidas correctamente',
      ]);
    } else {

      $allData = $ordenes
        ->orderBy('created_at', 'desc')
        ->get();

      $data = $allData
        ->flatMap($buildRows)
        ->values();

      return response()->json([
        'data' => $data,
        'respuesta' => true,
        'status' => [
          'code' => 200,
          'message' => 'Patient orders retrieved successfully',
        ],
        'mensaje' => 'Órdenes del paciente obtenidas correctamente (sin paginación)',
      ]);
    }
  }



  public function obtenerOrdenPaciente($id_paciente, $nroOrdenId)
  {
    $pacienteExists = DB::table('pacientes')
      ->where('id_paciente', $id_paciente)
      ->exists();

    if (!$pacienteExists) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Paciente no encontrado',
        'status' => [
          'code' => 404,
          'message' => 'Patient not found'
        ]
      ], 404);
    }

    $contadorFasesQuery = DB::table('fases_ordenes')
      ->select(
        'ordenes_id',
        DB::raw('COUNT(*) as total_fases'),
        DB::raw('SUM(1) as fases_completadas')
      )
      ->groupBy('ordenes_id');

    $ultimaFaseQuery = DB::table('fases_ordenes as fo2')
      ->select(
        'fo2.ordenes_id',
        DB::raw('
        CASE
          WHEN fo2.status = 0 THEN (
            SELECT tipo_fase_orden_id
            FROM fases_ordenes
            WHERE ordenes_id = fo2.ordenes_id
              AND id < fo2.id
            ORDER BY id DESC
            LIMIT 1
          )
          ELSE fo2.tipo_fase_orden_id
        END as ultima_fase_tipo_id
      '),
        DB::raw('
        CASE
          WHEN fo2.status = 0 THEN (
            CASE
              WHEN (
                SELECT tipo_fase_orden_id
                FROM fases_ordenes
                WHERE ordenes_id = fo2.ordenes_id
                  AND id < fo2.id
                ORDER BY id DESC
                LIMIT 1
              ) IS NULL THEN \'Nuevo\'
              WHEN (
                SELECT tipo_fase_orden_id
                FROM fases_ordenes
                WHERE ordenes_id = fo2.ordenes_id
                  AND id < fo2.id
                ORDER BY id DESC
                LIMIT 1
              ) = 1 THEN \'Enviado\'
              WHEN (
                SELECT tipo_fase_orden_id
                FROM fases_ordenes
                WHERE ordenes_id = fo2.ordenes_id
                  AND id < fo2.id
                ORDER BY id DESC
                LIMIT 1
              ) = 2 THEN \'En Confección\'
              WHEN (
                SELECT tipo_fase_orden_id
                FROM fases_ordenes
                WHERE ordenes_id = fo2.ordenes_id
                  AND id < fo2.id
                ORDER BY id DESC
                LIMIT 1
              ) = 3 THEN \'Listo\'
              WHEN (
                SELECT tipo_fase_orden_id
                FROM fases_ordenes
                WHERE ordenes_id = fo2.ordenes_id
                  AND id < fo2.id
                ORDER BY id DESC
                LIMIT 1
              ) = 4 THEN \'Retirado\'
              ELSE \'Desconocido\'
            END
          )
          ELSE (
            CASE
              WHEN fo2.tipo_fase_orden_id IS NULL THEN \'Nuevo\'
              WHEN fo2.tipo_fase_orden_id = 1 THEN \'Enviado\'
              WHEN fo2.tipo_fase_orden_id = 2 THEN \'En Confección\'
              WHEN fo2.tipo_fase_orden_id = 3 THEN \'Listo\'
              WHEN fo2.tipo_fase_orden_id = 4 THEN \'Retirado\'
              ELSE \'Desconocido\'
            END
          )
        END as ultima_fase_nombre
      ')
      )
      ->whereRaw('fo2.id = (
      SELECT MAX(id)
      FROM fases_ordenes
      WHERE ordenes_id = fo2.ordenes_id
    )');

    $primeraFaseQuery = DB::table('fases_ordenes as fo')
      ->join(
        'tipos_fases_ordenes as tfo',
        'fo.tipo_fase_orden_id',
        '=',
        'tfo.id'
      )
      ->leftJoinSub(
        $contadorFasesQuery,
        'contador_fases',
        'fo.ordenes_id',
        '=',
        'contador_fases.ordenes_id'
      )
      ->leftJoin('fases_ordenes as fase4', function ($join) {
        $join->on('fo.ordenes_id', '=', 'fase4.ordenes_id')
          ->where('fase4.tipo_fase_orden_id', 5)
          ->where('fase4.status', 1);
      })
      ->select(
        'fo.ordenes_id',
        'fo.laboratorio as laboratorio_primera_fase',
        'fo.observacion as observacion_primera_fase',
        'fo.fecha_fase as fecha_primera_fase',
        'contador_fases.total_fases',
        'contador_fases.fases_completadas',
        DB::raw('DATEDIFF(CURRENT_DATE, fo.fecha_fase) as dias_transcurridos'),
        DB::raw("CASE
        WHEN EXISTS (
          SELECT 1 FROM fases_ordenes
          WHERE ordenes_id = fo.ordenes_id AND tipo_fase_orden_id = 5
        ) THEN 'Completado'
        WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) <= 6 THEN 'Ok'
        WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) = 7 THEN 'Advertencia'
        WHEN DATEDIFF(CURRENT_DATE, fo.fecha_fase) >= 8 THEN 'Critico'
        ELSE 'sin_status'
      END as status_primera_fase")
      )
      // El conteo arranca en la fase Enviado (tipo 2); si aún no existe su registro,
      // se toma la fase Nuevo completada (momento en que la orden pasó a Enviado).
      ->whereRaw('fo.id = COALESCE(
      (SELECT MIN(id) FROM fases_ordenes WHERE ordenes_id = fo.ordenes_id AND tipo_fase_orden_id = 2),
      (SELECT MIN(id) FROM fases_ordenes WHERE ordenes_id = fo.ordenes_id AND tipo_fase_orden_id = 1 AND status = 1),
      (SELECT MIN(id) FROM fases_ordenes WHERE ordenes_id = fo.ordenes_id AND tipo_fase_orden_id = 5)
    )');

    $fechaRetiradoQuery = DB::table('fases_ordenes')
      ->select(
        'ordenes_id',
        DB::raw('MAX(fecha_fase) as fecha_retirado')
      )
      ->where('tipo_fase_orden_id', 5)
      ->where('status', 1)
      ->groupBy('ordenes_id');

    $orden = DB::table('ordenes')
      ->leftJoin('usuarios', 'ordenes.elaborado_por', '=', 'usuarios.id_usuario')
      ->leftJoin('pacientes', 'ordenes.id_paciente', '=', 'pacientes.id_paciente')
      ->leftJoin('sucursales', 'ordenes.id_sucursal', '=', 'sucursales.id_sucursal')
      ->leftJoinSub(
        $primeraFaseQuery,
        'primeras_fases',
        'ordenes.id_orden',
        '=',
        'primeras_fases.ordenes_id'
      )
      ->leftJoinSub(
        $ultimaFaseQuery,
        'ultima_fase',
        'ordenes.id_orden',
        '=',
        'ultima_fase.ordenes_id'
      )
      ->leftJoinSub(
        $fechaRetiradoQuery,
        'fase_retirado',
        'ordenes.id_orden',
        '=',
        'fase_retirado.ordenes_id'
      )
      ->select(
        'ordenes.*',
        'primeras_fases.*',
        DB::raw("COALESCE(ultima_fase.ultima_fase_tipo_id, 0) as ultima_fase_tipo_id"),
        DB::raw("COALESCE(ultima_fase.ultima_fase_nombre, 'Nuevo') as ultima_fase_nombre"),
        DB::raw("
        CASE
          WHEN COALESCE(ultima_fase.ultima_fase_tipo_id, 0) = 5
            AND fase_retirado.fecha_retirado IS NOT NULL
          THEN DATEDIFF(fase_retirado.fecha_retirado, ordenes.created_at)
          ELSE DATEDIFF(CURRENT_DATE, ordenes.created_at)
        END as dias_en_proceso
      "),
        'pacientes.nombres as paciente_nombres',
        'pacientes.apellidos as paciente_apellidos',
        'pacientes.celular as paciente_celular',
        'sucursales.nombre as sucursal_nombre',
        'sucursales.ubicacion_maps as sucursal_ubicacion',
        'usuarios.nombre as elaborado_por',
        DB::raw("
        CASE
          WHEN ordenes.lente_contacto = 1 THEN 'contacto'
          WHEN ordenes.lente_escleral_onefit_med = 1 THEN 'onefitmed'
          WHEN ordenes.lente_escleral_onefit = 1 THEN 'onefit'
          ELSE 'aro'
        END as tipo_lente
      ")
      )
      ->where('ordenes.id_paciente', $id_paciente)
      ->where('ordenes.nro_orden_id', $nroOrdenId)
      ->first();

    if (!$orden) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Orden no encontrada para el paciente',
        'status' => [
          'code' => 404,
          'message' => 'Order not found'
        ]
      ], 404);
    }

    $orden = collect($orden)->map(function ($value, $key) {
      if (in_array($key, [
        'nro_orden',
        'ordenes_id',
        'pagado',
        'id_paciente',
        'id_sucursal',
        'lente_contacto',
        'correccion'
      ])) {
        return (int) $value;
      }

      return $value;
    })->toArray();

    // Valores guardados al crear la orden; si Interfuerza responde se actualizan con los vigentes
    $orden['cotizacion_estado'] = $orden['cotizacion_estado'] ?? null;
    $orden['cotizacion_fecha'] = $orden['cotizacion_fecha'] ?? null;
    $orden['cotizacion_subtotal'] = $orden['cotizacion_subtotal'] ?? null;
    $orden['cotizacion_total'] = $orden['cotizacion_total'] ?? null;

    if (!empty($orden['nro_cotizacion'])) {
      try {
        $payload = [
          'class' => 'GET',
          'action' => 'quote',
          'id' => $orden['nro_cotizacion']
        ];

        $response = $this->interfuerza
          ->withConfig(InterfuerzaService::V4_URL, InterfuerzaService::V4_TOKEN)
          ->request($payload);

        if ($response->successful()) {
          $body = $response->json();
          $quoteData = $body['quote'] ?? null;
          $interfuerzaQuote = $quoteData[0]['Quote'] ?? null;

          if ($interfuerzaQuote) {
            $orden['cotizacion_estado'] = $interfuerzaQuote['Status'] ?? $orden['cotizacion_estado'];
            $orden['cotizacion_fecha'] = $interfuerzaQuote['Date'] ?? $orden['cotizacion_fecha'];
            $orden['cotizacion_subtotal'] = $interfuerzaQuote['SubTotal'] ?? $orden['cotizacion_subtotal'];
            // El primer total conocido se conserva; cotizacion_total queda con el último
            $orden['cotizacion_total_inicial'] = $orden['cotizacion_total_inicial']
              ?? $orden['cotizacion_total']
              ?? $interfuerzaQuote['Total']
              ?? null;
            $orden['cotizacion_total'] = $interfuerzaQuote['Total'] ?? $orden['cotizacion_total'];

            Ordenes::where('id_orden', $orden['id_orden'])->update([
              'cotizacion_estado' => $orden['cotizacion_estado'],
              'cotizacion_fecha' => $orden['cotizacion_fecha'],
              'cotizacion_subtotal' => $orden['cotizacion_subtotal'],
              'cotizacion_total' => $orden['cotizacion_total'],
              'cotizacion_total_inicial' => $orden['cotizacion_total_inicial'],
            ]);
          }
        }
      } catch (\Throwable $e) {
        // Se mantienen los valores guardados en la orden
      }
    }

    $orden['orden_anticipos'] = DB::table('orden_anticipos')
      ->join(
        'anticipos',
        'orden_anticipos.id_anticipo',
        '=',
        'anticipos.id_anticipo'
      )
      ->where('orden_anticipos.id_orden', $orden['id_orden'])
      ->select(
        'orden_anticipos.id_anticipo',
        'orden_anticipos.monto_aplicado',
        'anticipos.referencia',
        'anticipos.fecha',
        'anticipos.tipo',
        'anticipos.monto'
      )
      ->get()
      ->toArray();

    return response()->json([
      'respuesta' => true,
      'data' => $orden,
      'status' => [
        'code' => 200,
        'message' => 'Order retrieved successfully'
      ],
      'mensaje' => 'Orden obtenida correctamente'
    ], 200);
  }


  public function verContactoOrden($id_orden)
  {

    $data = ContactoOrden::join('usuarios', 'usuarios.id_usuario', 'contactos_ordenes.usuario_id')
      ->select(
        'contactos_ordenes.*',
        'usuarios.nombre',
      )
      ->where('contactos_ordenes.ordenes_id', $id_orden)
      ->orderBy('contactos_ordenes.created_at', 'desc')
      ->get();

    return response()->json([
      'data' => $data,
      'respuesta' => true,
      'status' => [
        'code' => 200,
        'message' => 'Contacto orders retrieved successfully',
      ],
      'mensaje' => 'Contactos de Órdenes del paciente obtenidas correctamente',
    ], 200);
  }

  public function verOrdenPdf($id_orden)
  {
    $orden = Ordenes::join('sucursales', 'sucursales.id_sucursal', 'ordenes.id_sucursal')
      ->join('pacientes', 'pacientes.id_paciente', 'ordenes.id_paciente')
      ->select(
        'ordenes.*',
        'sucursales.nombre',
        'pacientes.nombres',
        'pacientes.apellidos',
      )
      ->where('ordenes.id_orden', $id_orden)
      ->first();

    if (!$orden) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Orden no encontrada',
      ], 404);
    }

    $tipoLente = 'aro';

    if ((int) $orden->lente_contacto === 1) {
      $tipoLente = 'contacto';
    } elseif ((int) $orden->lente_escleral_onefit === 1) {
      $tipoLente = 'onefit';
    } elseif ((int) $orden->lente_escleral_onefit_med === 1) {
      $tipoLente = 'onefitmed';
    }

    $data = [
      'fecha_solicitud' => $orden->created_at,
      'nro_orden' => $orden->nro_orden_id,
      'tipo_lente' => $tipoLente,
      'esfera_od' => $orden->esfera_od,
      'esfera_oi' => $orden->esfera_oi,
      'cilindro_od' => $orden->cilindro_od,
      'cilindro_oi' => $orden->cilindro_oi,
      'eje_od' => $orden->eje_od,
      'eje_oi' => $orden->eje_oi,
      'add_od' => $orden->add_od,
      'add_oi' => $orden->add_oi,
      'prisma_od' => $orden->prisma_od,
      'prisma_oi' => $orden->prisma_oi,
      'distancia_od' => $orden->distancia_od,
      'distancia_oi' => $orden->distancia_oi,
      'altura_od' => $orden->altura_od,
      'altura_oi' => $orden->altura_oi,
      'material_od' => $orden->material_od,
      'material_oi' => $orden->material_oi,
      'tipo_cristal_od' => $orden->tipo_cristal_od,
      'tipo_cristal_oi' => $orden->tipo_cristal_oi,
      'tratamientos_od' => $orden->tratamientos_od,
      'tratamientos_oi' => $orden->tratamientos_oi,
      'tipo_corredor' => $orden->tipo_corredor,
      'poder_od' => $orden->poder_od,
      'poder_oi' => $orden->poder_oi,
      'dia_od' => $orden->dia_od,
      'dia_oi' => $orden->dia_oi,
      'edge_od' => $orden->edge_od,
      'edge_oi' => $orden->edge_oi,
      'pfsd_od' => $orden->pfsd_od,
      'pfsd_oi' => $orden->pfsd_oi,
      'cb_od' => $orden->cb_od,
      'cb_oi' => $orden->cb_oi,
      'ct_od' => $orden->ct_od,
      'ct_oi' => $orden->ct_oi,
      'sag_od' => $orden->sag_od,
      'sag_oi' => $orden->sag_oi,
      'mid_od' => $orden->mid_od,
      'mid_oi' => $orden->mid_oi,
      'lim_od' => $orden->lim_od,
      'lim_oi' => $orden->lim_oi,
      'edg_od' => $orden->edg_od,
      'edg_oi' => $orden->edg_oi,
      'l_uno' => $orden->l_uno ?? "-",
      'l_dos' => $orden->l_dos ?? "-",
      'l_tres' => $orden->l_tres ?? "-",
      'l_cuatro' => $orden->l_cuatro ?? "-",
      'l_cinco' => $orden->l_cinco ?? "-",
      'color' => $orden->color ?? "_",
      'codigo' => $orden->codigo ?? "_",
      'marca' => $orden->marca ?? "_",
      'marca_oi' => $orden->marca_oi ?? "_",
      'tipo_aro' => $orden->tipo_aro ?? "_",
      'observaciones' => $orden->observaciones ?? "_",
      'aro_centevi' => $orden->aro_centevi,
      'aro_propio' => $orden->aro_propio,
      'lente_contacto' => $orden->lente_contacto,
      'lente_escleral_onefit' => $orden->lente_escleral_onefit,
      'lente_escleral_onefit_med' => $orden->lente_escleral_onefit_med,
      'sucursal' => $orden->nombre ?? '',

      'nro_cotizacion' => $orden->nro_cotizacion,
      'nombres_apellidos_paciente' => ($orden->nombres
        ? explode(' ', trim($orden->nombres))[0]
        : '')
        . ' ' .
        ($orden->apellidos
          ? explode(' ', trim($orden->apellidos))[0]
          : '')
    ];

    $pdf = Pdf::loadView('pdf/ordenPdf', $data);

    return $pdf->stream('orden.pdf', [
      'Content-Type' => 'application/pdf',
      'Content-Disposition' => 'inline; filename="orden_' . $id_orden . '.pdf"'
    ]);
  }

  public function verCorrecionPdf($id_correcion, $numero_correcion)
  {

    $orden = CorrecionesOrdenes::join(
      'ordenes',
      'ordenes.id_orden',
      'correciones_ordenes.ordenes_id'
    )
      ->join('sucursales', 'sucursales.id_sucursal', 'ordenes.id_sucursal')
      ->join('pacientes', 'pacientes.id_paciente', 'ordenes.id_paciente')
      ->select(
        'correciones_ordenes.*',
        'sucursales.nombre',
        'pacientes.nombres',
        'pacientes.apellidos',
      )
      ->where('correciones_ordenes.id', $id_correcion)
      ->first();
    $data = [
      'fecha_solicitud' => $orden['created_at'],
      'nro_orden' => $numero_correcion,
      'lenteContacto' => false,
      'esfera_od' => $orden['esfera_od'],
      'cilindro_od' => $orden['cilindro_od'],
      'eje_od' => $orden['eje_od'],
      'add_od' => $orden['add_od'],
      'prisma_od' => $orden['prisma_od'],
      'distancia_od' => $orden['distancia_od'],
      'altura_od' => $orden['altura_od'],
      'esfera_oi' => $orden['esfera_oi'],
      'cilindro_oi' => $orden['cilindro_oi'],
      'eje_oi' => $orden['eje_oi'],
      'add_oi' => $orden['add_oi'],
      'prisma_oi' => $orden['prisma_oi'],
      'distancia_oi' => $orden['distancia_oi'],
      'altura_oi' => $orden['altura_oi'],
      'material_od' => $orden['material_od'],
      'material_oi' => $orden['material_oi'],
      'tipo_cristal_od' => $orden['tipo_cristal_od'],
      'tipo_cristal_oi' => $orden['tipo_cristal_oi'],
      'tipo_corredor' => $orden['tipo_corredor'],
      'l_uno' => $orden['l_uno'] ?? "-",
      'l_dos' => $orden['l_dos'] ?? "-",
      'l_tres' => $orden['l_tres'] ?? "-",
      'l_cuatro' => $orden['l_cuatro'] ?? "-",
      'l_cinco' => $orden['l_cinco'] ?? "-",
      'color' => $orden['color'] ?? "_",
      'codigo' => $orden['codigo'] ?? "_",
      'marca' => $orden['marca'] ?? "_",
      'marca_oi' => $orden['marca_oi'] ?? "_",
      'tipo_aro' => $orden['tipo_aro'] ?? "_",
      'observaciones' => $orden['observaciones'] ?? "_",
      'aro_centevi' => $orden['aro_centevi'],
      'aro_propio' => $orden['aro_propio'],
      'lente_contacto' => $orden['ordenes.lente_contacto'],
      'tratamientos_oi' => $orden['tratamientos_oi'],
      'tratamientos_od' => $orden['tratamientos_od'],
      'sucursal' => $orden['nombre'] ?? '',
      'nombres_apellidos_paciente' => ($orden['nombres'] ? explode(' ', trim($orden['nombres']))[0] : '')
        . ' '
        . ($orden['apellidos'] ? explode(' ', trim($orden['apellidos']))[0] : '')
    ];

    $pdf = Pdf::loadView('pdf/ordenPdf', $data);
    return $pdf->stream('orden.pdf', [
      'Content-Type' => 'application/pdf',
      'Content-Disposition' => 'inline; filename="orden_' . $id_correcion . '.pdf"'
    ]);
  }

  public function verOrdenPdfSize($id_orden)
  {
    $orden = Ordenes::join('sucursales', 'sucursales.id_sucursal', 'ordenes.id_sucursal')
      ->join('pacientes', 'pacientes.id_paciente', 'ordenes.id_paciente')
      ->select(
        'ordenes.*',
        'sucursales.nombre',
        'pacientes.nombres',
        'pacientes.apellidos',
      )
      ->where('ordenes.id_orden', $id_orden)
      ->first();

    if (!$orden) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Orden no encontrada',
      ], 404);
    }

    $tipoLente = 'aro';

    if ((int) $orden->lente_contacto === 1) {
      $tipoLente = 'contacto';
    } elseif ((int) $orden->lente_escleral_onefit === 1) {
      $tipoLente = 'onefit';
    } elseif ((int) $orden->lente_escleral_onefit_med === 1) {
      $tipoLente = 'onefitmed';
    }

    $data = [
      'fecha_solicitud' => $orden->created_at,
      'nro_orden' => $orden->nro_orden_id,

      'tipo_lente' => $tipoLente,
      'esfera_od' => $orden->esfera_od,
      'esfera_oi' => $orden->esfera_oi,
      'cilindro_od' => $orden->cilindro_od,
      'cilindro_oi' => $orden->cilindro_oi,
      'eje_od' => $orden->eje_od,
      'eje_oi' => $orden->eje_oi,
      'add_od' => $orden->add_od,
      'add_oi' => $orden->add_oi,
      'prisma_od' => $orden->prisma_od,
      'prisma_oi' => $orden->prisma_oi,
      'distancia_od' => $orden->distancia_od,
      'distancia_oi' => $orden->distancia_oi,
      'altura_od' => $orden->altura_od,
      'altura_oi' => $orden->altura_oi,

      'material_od' => $orden->material_od,
      'material_oi' => $orden->material_oi,
      'tipo_cristal_od' => $orden->tipo_cristal_od,
      'tipo_cristal_oi' => $orden->tipo_cristal_oi,
      'tratamientos_od' => $orden->tratamientos_od,
      'tratamientos_oi' => $orden->tratamientos_oi,
      'tipo_corredor' => $orden->tipo_corredor,
      'poder_od' => $orden->poder_od,
      'poder_oi' => $orden->poder_oi,
      'dia_od' => $orden->dia_od,
      'dia_oi' => $orden->dia_oi,
      'edge_od' => $orden->edge_od,
      'edge_oi' => $orden->edge_oi,
      'pfsd_od' => $orden->pfsd_od,
      'pfsd_oi' => $orden->pfsd_oi,
      'cb_od' => $orden->cb_od,
      'cb_oi' => $orden->cb_oi,
      'ct_od' => $orden->ct_od,
      'ct_oi' => $orden->ct_oi,
      'sag_od' => $orden->sag_od,
      'sag_oi' => $orden->sag_oi,
      'mid_od' => $orden->mid_od,
      'mid_oi' => $orden->mid_oi,
      'lim_od' => $orden->lim_od,
      'lim_oi' => $orden->lim_oi,
      'edg_od' => $orden->edg_od,
      'edg_oi' => $orden->edg_oi,

      'l_uno' => $orden->l_uno ?? "-",
      'l_dos' => $orden->l_dos ?? "-",
      'l_tres' => $orden->l_tres ?? "-",
      'l_cuatro' => $orden->l_cuatro ?? "-",
      'l_cinco' => $orden->l_cinco ?? "-",

      'color' => $orden->color ?? "_",
      'codigo' => $orden->codigo ?? "_",
      'marca' => $orden->marca ?? "_",
      'marca_oi' => $orden->marca_oi ?? "_",
      'tipo_aro' => $orden->tipo_aro ?? "_",

      'observaciones' => $orden->observaciones ?? "_",
      'aro_centevi' => $orden->aro_centevi,
      'aro_propio' => $orden->aro_propio,
      'lente_contacto' => $orden->lente_contacto,
      'lente_escleral_onefit' => $orden->lente_escleral_onefit,
      'lente_escleral_onefit_med' => $orden->lente_escleral_onefit_med,
      'sucursal' => $orden->nombre ?? '',
      'nro_cotizacion' => $orden->nro_cotizacion,
      'nombres_apellidos_paciente' => ($orden->nombres
        ? explode(' ', trim($orden->nombres))[0]
        : '')
        . ' ' .
        ($orden->apellidos
          ? explode(' ', trim($orden->apellidos))[0]
          : '')
    ];

    $pdf = Pdf::loadView('pdf/ordenPdfSize', $data)
      ->setPaper([0, 0, 226.77, 841.89]);

    return $pdf->stream('orden.pdf', [
      'Content-Type' => 'application/pdf',
      'Content-Disposition' => 'inline; filename="orden_' . $id_orden . '.pdf"'
    ]);
  }

  public function verOrdenPdfSmall($id_orden)
  {

    $orden = Ordenes::join('sucursales', 'sucursales.id_sucursal', 'ordenes.id_sucursal')
      ->join('pacientes', 'pacientes.id_paciente', 'ordenes.id_paciente')
      ->select(
        'ordenes.*',
        'sucursales.nombre',
        'pacientes.nombres',
        'pacientes.apellidos',
      )
      ->where('ordenes.id_orden', $id_orden)
      ->first();
    $data = [
      'fecha_solicitud' => $orden['created_at'],
      'nro_orden' => $orden['nro_orden_id'],
      'lenteContacto' => false,
      'esfera_od' => $orden['esfera_od'],
      'cilindro_od' => $orden['cilindro_od'],
      'eje_od' => $orden['eje_od'],
      'add_od' => $orden['add_od'],
      'prisma_od' => $orden['prisma_od'],
      'distancia_od' => $orden['distancia_od'],
      'altura_od' => $orden['altura_od'],
      'esfera_oi' => $orden['esfera_oi'],
      'cilindro_oi' => $orden['cilindro_oi'],
      'eje_oi' => $orden['eje_oi'],
      'add_oi' => $orden['add_oi'],
      'prisma_oi' => $orden['prisma_oi'],
      'distancia_oi' => $orden['distancia_oi'],
      'altura_oi' => $orden['altura_oi'],
      'material_od' => $orden['material_od'],
      'material_oi' => $orden['material_oi'],
      'tipo_cristal_od' => $orden['tipo_cristal_od'],
      'tipo_cristal_oi' => $orden['tipo_cristal_oi'],
      'l_uno' => $orden['l_uno'] ?? "-",
      'l_dos' => $orden['l_dos'] ?? "-",
      'l_tres' => $orden['l_tres'] ?? "-",
      'l_cuatro' => $orden['l_cuatro'] ?? "-",
      'l_cinco' => $orden['l_cinco'] ?? "-",
      'color' => $orden['color'] ?? "_",
      'codigo' => $orden['codigo'] ?? "_",
      'marca' => $orden['marca'] ?? "_",
      'tipo_aro' => $orden['tipo_aro'] ?? "_",
      'observaciones' => $orden['observaciones'] ?? "_",
      'aro_centevi' => $orden['aro_centevi'],
      'aro_propio' => $orden['aro_propio'],
      'lente_contacto' => $orden['lente_contacto'],
      'tratamientos_oi' => $orden['tratamientos_oi'],
      'tratamientos_od' => $orden['tratamientos_od'],
      'sucursal' => $orden['nombre'] ?? '',
      'nombres_apellidos_paciente' => ($orden['nombres'] ? explode(' ', trim($orden['nombres']))[0] : '')
        . ' '
        . ($orden['apellidos'] ? explode(' ', trim($orden['apellidos']))[0] : '')
    ];

    $pdf = Pdf::loadView('pdf/ordenPdfSmall', $data)->setPaper([0, 0, 226.77, 841.89]);
    return $pdf->stream('orden.pdf', [
      'Content-Type' => 'application/pdf',
      'Content-Disposition' => 'inline; filename="orden_' . $id_orden . '.pdf"'
    ]);
  }

  public function migrarNroOrdenes()
  {
    try {
      DB::beginTransaction();

      // 1. Eliminar todos los registros de la tabla nro_ordenes
      DB::table('nro_ordenes')->delete();

      // 2. Insertar los valores únicos de nro_orden desde la tabla ordenes en nro_ordenes
      DB::table('nro_ordenes')->insertUsing(
        ['id'],
        DB::table('ordenes')->select('nro_orden')->distinct()
      );

      // 3. Actualizar el campo nro_orden_id en la tabla ordenes
      DB::table('ordenes')->update([
        'nro_orden_id' => DB::raw("(SELECT id FROM nro_ordenes WHERE nro_ordenes.id = ordenes.nro_orden)")
      ]);

      DB::commit();

      return response()->json([
        'message' => 'Migración completada exitosamente.'
      ], 200);
    } catch (\Exception $e) {
      DB::rollBack();
      return response()->json([
        'message' => 'Error al migrar los nro_ordenes.',
        'error' => $e->getMessage()
      ], 500);
    }
  }

  public function getOrdenesConTotal()
  {
    $ordenes = Ordenes::all();
    $total = Ordenes::count();

    return response()->json([
      'respuesta' => true,
      'mensaje' => 'Órdenes obtenidas correctamente',
      'total' => $total,
      'data' => $ordenes
    ], 200);
  }

  public function searchOrdenes(Request $request)
  {
    $query = $request->query('search');

    if (!$query) {
      // Si no se pasa el parámetro 'search', devolver las últimas 10 órdenes creadas
      $ordenes = Ordenes::latest()
        ->limit(10)
        ->get(['id_orden', 'nro_orden_id', 'id_paciente']);
    } else {
      // Si se pasa 'search', filtrar por 'nro_orden_id'
      $ordenes = Ordenes::where('nro_orden_id', 'LIKE', "%{$query}%")
        ->latest()
        ->limit(10)
        ->get(['id_orden', 'nro_orden_id', 'id_paciente']);
    }

    return response()->json([
      'data' => $ordenes->map(fn($o) => [
        'id' => (string) $o->id_orden,
        'display' => (string) $o->nro_orden_id,
        'id_paciente' => $o->id_paciente
      ])
    ], 200);
  }

  public function updateOrdenCancelada($id_orden)
  {
    $orden = Ordenes::find($id_orden);

    if (!$orden) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'Orden no encontrada',
        'status' => [
          'code' => 404,
          'message' => 'Order not found'
        ]
      ], 404);
    }

    // Alternar el estado de cancelada
    $orden->cancelada = !$orden->cancelada;

    $anticiposLiberados = 0;

    DB::transaction(function () use ($orden, &$anticiposLiberados) {
      $orden->save();

      if ($orden->cancelada) {
        $anticiposLiberados = $this->liberarAnticiposOrden($orden);
      }
    });

    return response()->json([
      'respuesta' => true,
      'mensaje' => 'Orden actualizada correctamente',
      'anticipos_liberados' => $anticiposLiberados,
      'data' => $orden
    ], 200);
  }

  /**
   * Libera los anticipos aplicados a una orden cancelada para que puedan usarse en otra,
   * excepto los que en Interfuerza ya están CLOSED.
   */
  private function liberarAnticiposOrden(Ordenes $orden): int
  {
    $idsAnticipos = DB::table('orden_anticipos')
      ->where('id_orden', $orden->id_orden)
      ->pluck('id_anticipo');

    if ($idsAnticipos->isEmpty()) {
      return 0;
    }

    $anticipos = Anticipo::whereIn('id_anticipo', $idsAnticipos)->get();

    // Refrescar el estado desde Interfuerza; si falla se usa el estado local
    try {
      app(AnticiposSyncService::class)->verificarEstados($anticipos);
      $anticipos = $anticipos->map->fresh();
    } catch (\Throwable $e) {
      Log::warning('No se pudo verificar el estado de los anticipos al cancelar la orden', [
        'id_orden' => $orden->id_orden,
        'error' => $e->getMessage(),
      ]);
    }

    $idsLiberar = $anticipos
      ->filter(fn($a) => strtoupper((string) $a->estado) !== 'CLOSED')
      ->pluck('id_anticipo');

    if ($idsLiberar->isEmpty()) {
      return 0;
    }

    return DB::table('orden_anticipos')
      ->where('id_orden', $orden->id_orden)
      ->whereIn('id_anticipo', $idsLiberar)
      ->delete();
  }

  public function diasOMesesDesdeUltimaOrden($id_paciente)
  {
    $ultimaOrden = Ordenes::where('id_paciente', $id_paciente)
      ->orderBy('created_at', 'desc')
      ->first();

    if (!$ultimaOrden) {
      return response()->json([
        'respuesta' => false,
        'mensaje' => 'El paciente no tiene órdenes registradas'
      ], 404);
    }

    $fechaUltimaOrden = Carbon::parse($ultimaOrden->created_at);
    $fechaActual = Carbon::now();

    $diff = $fechaUltimaOrden->diff($fechaActual);

    // Si es menor o igual a 31 días
    if ($diff->y === 0 && $diff->m === 0 && $diff->d <= 31) {
      return response()->json([
        'respuesta' => true,
        'tiempo' => $diff->d . ' días'
      ]);
    }

    // Convertir años a meses + meses del intervalo
    $totalMeses = ($diff->y * 12) + $diff->m;

    return response()->json([
      'respuesta' => true,
      'tiempo' => $totalMeses . ' meses ' . $diff->d . ' días'
    ]);
  }
}
