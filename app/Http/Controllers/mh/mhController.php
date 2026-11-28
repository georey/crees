<?php

namespace App\Http\Controllers\mh;

use App\Http\Requests;
use App\Http\Controllers\Controller;
use App\Models\hacienda\estadoFactura;
use App\Models\hacienda\factura;

use App\Services\mhService;
use Illuminate\Http\Request;
use App\Services\OAuthTransportFactory;
use Swift_Mailer;
use Mail;
use Response;
use Carbon\Carbon;
use PDF;
use App\Services\PdfService;
 use App\Services\MoneyService;
use Illuminate\Support\Facades\Config;
use App\Models\principal\prestamo;
use App\Models\principal\cliente;
use App\Models\catalogos\mh_actividad_economica;
use App\Models\catalogos\mh_departamento;
use App\Models\catalogos\mh_municipio;
use App\Models\catalogos\mh_distrito;
use Yajra\Datatables\Datatables;
use ZipArchive;
use Excel;

class mhController extends Controller
{
    protected $pdfService;
    protected $dte;

     protected $moneyService;

     protected $mhService;

    public function __construct(PdfService $pdfService, MoneyService $moneyService,mhService $mhService)
    {
        $this->middleware('menu');
        $this->pdfService = $pdfService;
         $this->moneyService = $moneyService;
        $this->dte = Config::get('dte');
        $this->mhService = $mhService;
    }

    public function index()
    {
        $data['prestamos'] = prestamo::getPrestamoActivosCliente();
        $data['actividades_economicas'] = mh_actividad_economica::all();
        $data['departamentos'] = mh_departamento::all();
        $data['municipios'] = mh_municipio::all();
        $data['distritos'] = mh_distrito::all();

        return view('hacienda.index')->with($data);
    }

    function generarSecuencia($value)
    {
        return str_pad($value, 15, '0', STR_PAD_LEFT);
    }

    public function generarFactura(Request $request)
    {
        $input = array_except($request->all(), ['_method', '_token']);
        $tipoDte = $request->input('tipo_dte', '01');
        $retiene_renta = $request->input('retiene_renta', false);
        $domiciliado = $request->input('domiciliado', false);
        $descripciones = $request->input('descripcion', []);
        $cantidades = $request->input('cantidad', []);
        $unidades = $request->input('unidad_medida', []);
        $precios = $request->input('precio_unitario', []);
        $tipo = $request->input('tipo', []);
        $descuento = $request->input('descuento', []);
        $no_suj = $request->input('no_suj', []);
        $exenta = $request->input('exenta', []);

        // Si es factura (01), usar el método original con cliente de BD
        if ($tipoDte == '01') {
            $cliente = cliente::findOrFail($input['cliente_id']);
            $cleared_descripciones=[];
            $cleared_cantidades=[];
            $cleared_unidades=[];
            $cleared_precios=[];
            $cleared_descuento=[];
            $cleared_no_suj=[];
            $cleared_exenta=[]; 
            $cleared_tipo=[];
            for ($i = 0; $i < count($descripciones); $i++) {
                if(!empty(trim($descripciones[$i]))){
                    $cleared_descripciones[] = trim($descripciones[$i]);                    
                    $cleared_cantidades[] = floatval($cantidades[$i]);
                    $cleared_unidades[] = intval($unidades[$i]);
                    $cleared_precios[] = floatval($precios[$i]);
                    $cleared_descuento[] = floatval($descuento[$i]);
                    $cleared_no_suj[] = isset($no_suj[$i]) ? boolval($no_suj[$i]) : false;
                    $cleared_exenta[] = isset($exenta[$i]) ? boolval($exenta[$i]) : false;
                    $cleared_tipo[] = 1;
                }
                 
            }
           
            $mh_factura = $this->mhService->generarFactura($cliente,$cleared_descripciones,$cleared_cantidades,$cleared_precios,$cleared_tipo,$cleared_unidades,$cleared_descuento,$cleared_no_suj,$cleared_exenta);
        } else {
            // Para crédito fiscal (03) y sujeto excluido (14), crear objeto con datos del formulario
            $telefono = trim((string) $request->input('telefono', ''));
            $digitosTelefono = preg_replace('/\D/', '', $telefono);
            if ($digitosTelefono !== '' && strlen($digitosTelefono) !== 8) {
                return redirect()->back()
                    ->withInput()
                    ->with('error', 'El teléfono del receptor debe contener los 8 dígitos, con formato 9999-9999.');
            }

            \Log::info('=== DATOS RECIBIDOS DEL FORMULARIO ===');
            \Log::info('Nombre: ' . $request->input('nombre'));
            \Log::info('Apellido: ' . $request->input('apellido'));
            \Log::info('NIT: ' . $request->input('nit'));
            \Log::info('NRC: ' . $request->input('nrc'));
            \Log::info('Correo: ' . $request->input('correo'));
            \Log::info('Teléfono: ' . $request->input('telefono'));
            \Log::info('Actividad económica: ' . $request->input('actividad_economica'));
            \Log::info('Departamento: ' . $request->input('departamento'));
            \Log::info('Municipio: ' . $request->input('municipio'));
            \Log::info('Dirección: ' . $request->input('complemento'));
            
            $cliente = new \stdClass();
            $cliente->nombre = $request->input('nombre');
            $cliente->apellido = $request->input('apellido');
            $cliente->nit = $request->input('nit');
            $cliente->tipo_documento = $request->input('tipo_documento');
            $cliente->num_documento = $request->input('num_documento');
            $cliente->nrc = $request->input('nrc');
            $cliente->correo = $request->input('correo');
            $cliente->telefono = $telefono;
            $actividad = $request->input('actividad_economica');
            $cliente->cod_actividad_economica = ($actividad === null || $actividad === '') ? null : $actividad;
            $cliente->departamento_codigo = $request->input('departamento');
            $cliente->municipio_codigo = $request->input('municipio');
            $cliente->distrito_codigo = $request->input('distrito');
            $cliente->direccion = $request->input('complemento');
            $cliente->observaciones_dte = $request->input('observaciones');
            $cliente->condicion_operacion = $request->input('condicion_operacion');
            $cliente->codigo_forma_pago = $request->input('codigo_forma_pago');
            $cliente->referencia_pago = $request->input('referencia_pago');
            $cliente->plazo_pago = $request->input('plazo_pago');
            $cliente->periodo_pago = $request->input('periodo_pago');
            $cliente->id = null;
            
            $mh_factura = $this->mhService->generarFacturaCustom($cliente,$descripciones,$cantidades,$precios,$tipo,$unidades,$descuento,$no_suj,$exenta,$tipoDte,$retiene_renta,$domiciliado);
        }
        
        // Generar PDF
        $this->generarFacturaPDF($mh_factura->id);
        
        // Determinar mensaje según el estado de la factura
        $mensaje = '';
        if ($mh_factura->estado == estadoFactura::CERTIFICADA || $mh_factura->estado == estadoFactura::CLIENTE) {
            $mensaje = 'Factura generada y certificada exitosamente. Correo enviado al cliente.';
        } else if ($mh_factura->estado == estadoFactura::RECHAZADA) {
            $mensaje = 'La factura fue rechazada por el Ministerio de Hacienda.';
        }
        
        return redirect('hacienda/facturas')->with('success', $mensaje);
    }

    function obtenerInfoEmpresa(){
        $direccion_emisor = [
            'departamento' => $this->dte['departamento'],
            'municipio' => $this->dte['municipio'],
            'complemento' => $this->dte['direccion']
        ];
        $nombre_comercial = $this->dte['nombre'];
        $telefono =$this->dte['telefono'];
        return ["nombre"=>$nombre_comercial,"telefono"=>$telefono,"direccion"=>$direccion_emisor,'actividad_economica' => $this->dte['actividad_economica'],'correo' => $this->dte['correo']];
    }

     public function generarFacturaPDF($id, $enviar_correo=false)
    {
        $carbon = new Carbon();
        $data['fecha'] = $carbon;
        $factura = factura::findOrFail($id);
        $data['factura'] = $factura;
        $data['json'] = json_decode($factura->json) ;
        $data["crees"] = $this->obtenerInfoEmpresa();
        $data['montoLetras'] = $this->moneyService->convertirMontoADolares($data["json"]->resumen->totalPagar);
        $data['destinatario'] = isset($data['json']->sujetoExcluido) ? $data['json']->sujetoExcluido : $data['json']->receptor;
       
        // Incrustar logo como base64 para PDF
        $logoPath = public_path('img/logo_mini_75.jpg');
        if (file_exists($logoPath)) {
            $logoType = pathinfo($logoPath, PATHINFO_EXTENSION);
            $logoData = base64_encode(file_get_contents($logoPath));
            $data['logo_mini_75_base64'] = 'data:image/' . $logoType . ';base64,' . $logoData;
        } else {
            $data['logo_mini_75_base64'] = '';
        }

        $pdf = PDF::loadView('pdf.mh_factura', $data);        
        if($enviar_correo){
            $transport = OAuthTransportFactory::make();
            $mailer = new Swift_Mailer($transport);
            Mail::setSwiftMailer($mailer);
            $correo = ($factura->cliente && $factura->cliente->correo) ? $factura->cliente->correo : $this->dte['correo'];
            $bccCorreo = $this->dte['correo'];
            $pdfContent = $pdf->output();
            Mail::send('emails.factura', $data, function ($message) use ($pdfContent,$correo, $bccCorreo)  {
                $message->to($correo)
                        ->bcc($bccCorreo)
                        ->subject('Servicios crediticios de El Salvador')
                        ->attachData($pdfContent, 'factura.pdf', [
                            'mime' => 'application/pdf',
                        ]);
            });
            return response()->json(['status' => 'Correo enviado']);
        }
        $nombreArchivo = $factura->cliente ? $factura->cliente->nombreCompleto() : 'CLIENTE';
        return $pdf->download('FACTURA - '.$nombreArchivo.'.pdf');
    }

    public function facturas()
    {
        return view('hacienda.facturas');
    }

    public function getDataTable(Request $request)
    {
        return Datatables::of(factura::getFacturas($request->input('fecha_inicio'), $request->input('fecha_fin')))
        ->addColumn('estado', function ($row) {
            return $row->estado;
        })
        ->addColumn('nombre_completo', function ($row) {
            // Si tiene cliente_id, usar nombre del cliente
            if ($row->nombre_completo && trim($row->nombre_completo) != '') {
                return $row->nombre_completo;
            }
            
            // Si no tiene cliente, obtener nombre del JSON
            $json = json_decode($row->json);
            if (isset($json->sujetoExcluido->nombre)) {
                return $json->sujetoExcluido->nombre;
            } elseif (isset($json->receptor->nombre)) {
                return $json->receptor->nombre;
            }
            
            return 'Sin nombre';
        })
        ->addColumn('tipo_dte_nombre', function ($row) {
            switch ($row->tipo_dte) {
                case '01':
                    return 'Factura';
                case '03':
                    return 'Crédito Fiscal';
                case '14':
                    return 'Sujeto Excluido';
                default:
                    return $row->tipo_dte ? 'Tipo ' . $row->tipo_dte : 'Tipo desconocido';
            }
        })
        ->addColumn('estado_nombre', function ($row) {
        switch ($row->estado) {
            case estadoFactura::CREADA:
                return 'Creada';
            case estadoFactura::ENVIADA:
                return 'Enviada';
            case estadoFactura::RECHAZADA:
                return 'Rechazada';
            case estadoFactura::CERTIFICADA:
                return 'Certificada';
            case estadoFactura::PENDIENTE:
                return 'Pendiente';
            case estadoFactura::CLIENTE:
                return 'Cliente';
            case estadoFactura::ANULADA:
                return 'Anulada';
            default:
                return 'Desconocido';
        }
    })
         ->filterColumn('nombre_completo', function($query, $keyword) {
                            $query->whereRaw("LOWER(clientes.nombre) like LOWER(?) or LOWER(clientes.apellido) like LOWER(?)", ["%{$keyword}%", "%{$keyword}%"]);
                        })
        ->filterColumn('tipo_dte_nombre', function($query, $keyword) {
            $keyword = strtolower(trim($keyword));
            if (strpos($keyword, 'factura') !== false && strpos($keyword, 'crédito') === false && strpos($keyword, 'credito') === false) {
                $query->whereRaw("mh_factura.json LIKE '%\"tipoDte\":\"01\"%'");
            } elseif (strpos($keyword, 'crédito') !== false || strpos($keyword, 'credito') !== false || strpos($keyword, 'fiscal') !== false) {
                $query->whereRaw("mh_factura.json LIKE '%\"tipoDte\":\"03\"%'");
            } elseif (strpos($keyword, 'excluido') !== false || strpos($keyword, 'sujeto') !== false) {
                $query->whereRaw("mh_factura.json LIKE '%\"tipoDte\":\"14\"%'");
            } else {
                // Si busca por número de tipo directamente, buscar en el JSON
                $query->whereRaw("mh_factura.json LIKE ?", ['%"tipoDte":"' . $keyword . '"%']);
            }
        })
        ->filterColumn('estado_nombre', function($query, $keyword) {
        $keyword = strtolower(trim($keyword));
        if ($keyword === 'creada') {
            $query->where('estado', estadoFactura::CREADA);
        } elseif ($keyword === 'enviada') {
            $query->where('estado', estadoFactura::ENVIADA);
        } elseif ($keyword === 'rechazada') {
            $query->where('estado', estadoFactura::RECHAZADA);
        } elseif ($keyword === 'certificada') {
            $query->where('estado', estadoFactura::CERTIFICADA);
        } elseif ($keyword === 'pendiente') {
            $query->where('estado', estadoFactura::PENDIENTE);
        } elseif ($keyword === 'cliente') {
            $query->where('estado', estadoFactura::CLIENTE);
        }
            elseif ($keyword === 'anulada') {
            $query->where('estado', estadoFactura::ANULADA);
        } else {
            $query->whereRaw('1 = 0');
        }
    })
        ->filterColumn('fecha_factura', function($query, $keyword) {
                $query->whereRaw("DATE_FORMAT(mh_factura.created_at, '%d/%m/%Y') LIKE ?", ["%{$keyword}%"]);
        })
        ->make(true);
    }

    function correo($factura_id){         
        $factura = factura::findOrFail($factura_id);
        
        // Solo permitir si está en CERTIFICADA o CLIENTE
        if ($factura->estado != estadoFactura::CERTIFICADA && $factura->estado != estadoFactura::CLIENTE) {
            return redirect('hacienda/facturas')->with('error', 'Solo se puede reenviar correo si la factura está certificada o enviada al cliente');
        }
        $this->mhService->enviarCorreoFactura($factura);
        
        // $this->generarFacturaPDF($factura_id, true);
        
        // Cambiar estado a CLIENTE si estaba en CERTIFICADA
        // if ($factura->estado == estadoFactura::CERTIFICADA) {
        //     $factura->estado = estadoFactura::CLIENTE;
        //     $factura->save();
        // }
        
        return redirect('hacienda/facturas');
    }

    public function reenviarFactura($factura_id){
        $factura = factura::findOrFail($factura_id);
        
        // Solo permitir si está en RECHAZADA o CREADA
        if ($factura->estado != estadoFactura::RECHAZADA && $factura->estado != estadoFactura::CREADA) {
            return redirect('hacienda/facturas')->with('error', 'Solo se puede reenviar a hacienda si la factura está rechazada o creada');
        }
        
        $this->mhService->reenviarFactura($factura_id);
        return redirect('hacienda/facturas');
    }

    public function anularFactura($factura_id){
        $factura = factura::findOrFail($factura_id);
        // Solo permitir si no está ANULADA
        if ($factura->estado == estadoFactura::ANULADA) {
            return redirect('hacienda/facturas')->with('error', 'La factura ya está anulada');
        }

        try {
            $anulacionExitosa = $this->mhService->anularFactura($factura->id, 'Reversión de pago');
            if (!$anulacionExitosa) {
                return redirect()->back()->with('error', 'No se pudo anular la factura electrónica');
                }
        } catch (\Exception $e) {
            \Log::error('Error al anular factura: ' . $e->getMessage());
            return redirect()->back()->with('error', 'Error al anular factura: ' . $e->getMessage());
        }
        return redirect('hacienda/facturas');
    }

    public function contingenciaIndex()
    {
        $fecha = date('d-m-Y');
        // Buscar facturas rechazadas en la fecha seleccionada
        $facturas = \App\Models\hacienda\factura::where('estado', \App\Models\hacienda\estadoFactura::RECHAZADA)
            ->whereRaw('DATE_FORMAT(created_at, "%d-%m-%Y") = ?', [$fecha])
            ->get();
        return view('hacienda.contingencias')->with(['fecha' => $fecha, 'facturas' => $facturas]);
    }

    public function contingenciaFiltrar(Request $request)
    {
        $fecha = $request->input('fecha');
        $facturas = \App\Models\hacienda\factura::where('estado', \App\Models\hacienda\estadoFactura::RECHAZADA)
            ->whereRaw('DATE_FORMAT(created_at, "%d-%m-%Y") = ?', [$fecha])
            ->get();
        return view('hacienda.contingencias')->with(['fecha' => $fecha, 'facturas' => $facturas]);
    }

        /**
     * Procesa la creación de contingencia para facturas seleccionadas.
     */
    public function crearContingencia(Request $request)
    {
        $ids = $request->input('facturas', []);
        $motivo = $request->input('motivo', 'Falla en el servicio de internet');
        $fInicio = $request->input('fInicio', '');
        $fFin = $request->input('fFin', '');
        $hInicio = $request->input('hInicio', '');
        $hFin = $request->input('hFin', '');
        if (empty($ids)) {
            return redirect()->back()->with('error', 'Debe seleccionar al menos una factura.');
        }
        $this->mhService->contingencia($ids, $motivo, $fInicio, $fFin, $hInicio, $hFin  );
        return redirect()->back()->with('success', 'Contingencia creada para las facturas: ' . implode(', ', $ids));
    }

        /**
     * Descargar todas las facturas en el rango de fechas
     */
    public function descargarTodo(Request $request)
    {
        set_time_limit(0);
        $fecha_inicio = $request->input('fecha_inicio');
        $fecha_fin = $request->input('fecha_fin');
        $tipo_descarga = $request->input('btn_submit');
        $inicio = \DateTime::createFromFormat('d-m-Y H:i:s', $fecha_inicio . ' 00:00:00');
        $fin = \DateTime::createFromFormat('d-m-Y H:i:s', $fecha_fin  . ' 23:59:59');
        $facturas = factura::where('tipo_dte', 1)
            ->whereBetween('created_at', [$inicio, $fin])
            ->whereIn('estado', [4, 5, 6])
            ->whereNotNull('sello_recepcion')
            ->orderBy('numero_control', 'asc')
            ->get();

        if ($facturas->isEmpty()) {
            return back()->with('error', 'No hay facturas en el rango seleccionado.');
        }

        switch ($tipo_descarga) {
            case 'zip':
                $zip = new ZipArchive();
                $zipFileName = storage_path('app/facturas_descarga_' . date('Ymd_His') . '.zip');
                if ($zip->open($zipFileName, ZipArchive::CREATE) !== TRUE) {
                    return back()->with('error', 'No se pudo crear el archivo ZIP.');
                }
                foreach ($facturas as $factura) {
                    // Usar la función individual para generar el PDF y obtener el contenido
                    $pdfResponse = $this->generarFacturaPDFZip($factura->id);
                    if ($pdfResponse && isset($pdfResponse['content']) && isset($pdfResponse['filename'])) {
                        // Agregar PDF
                        $zip->addFromString($pdfResponse['filename'], $pdfResponse['content']);
                        // Generar nombre para el JSON
                        $jsonFileName = preg_replace('/\.pdf$/i', '.json', $pdfResponse['filename']);
                        // Obtener y formatear el JSON de la factura
                        $jsonData = $factura->json;
                        $jsonPretty = json_encode(json_decode($jsonData), JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE);
                        $zip->addFromString($jsonFileName, $jsonPretty);
                    }
                }
                $zip->close();
                return response()->download($zipFileName)->deleteFileAfterSend(true);
            case 'xls':
                $lastRow = count($facturas) + 2;
                Excel::create('Reporte de facturas '.$fecha_inicio.' a '.$fecha_fin.' '.date("Ymd"), function ($excel) use($facturas,$lastRow){
                    $excel->sheet('Facturas', function ($sheet) use($facturas,$lastRow){
                        $sheet->setOrientation('landscape');
                        $sheet->setCellValue('G' . $lastRow, '=SUM(G2:G' . ($lastRow - 1) . ')');
                        $sheet->setCellValue('H' . $lastRow, '=SUM(H2:H' . ($lastRow - 1) . ')');
                        $sheet->setCellValue('I' . $lastRow, '=SUM(I2:I' . ($lastRow - 1) . ')');
                        $sheet->setCellValue('J' . $lastRow, '=SUM(J2:J' . ($lastRow - 1) . ')');
                        $sheet->getStyle('G' . $lastRow)->getFont()->setBold(true);
                        $sheet->getStyle('G' . $lastRow)->getNumberFormat()->setFormatCode('"$"#,##0.00');
                        $sheet->getStyle('H' . $lastRow)->getFont()->setBold(true);
                        $sheet->getStyle('H' . $lastRow)->getNumberFormat()->setFormatCode('"$"#,##0.00');
                        $sheet->getStyle('I' . $lastRow)->getFont()->setBold(true);
                        $sheet->getStyle('I' . $lastRow)->getNumberFormat()->setFormatCode('"$"#,##0.00');
                        $sheet->getStyle('J' . $lastRow)->getFont()->setBold(true);
                        $sheet->getStyle('J' . $lastRow)->getNumberFormat()->setFormatCode('"$"#,##0.00');
                        $sheet->loadView('hacienda.tabla_facturas', ['facturas' => $facturas]);
                    });
                })->export('xls');
                break;
                return;  
            default:
                return back()->with('error', 'Tipo de descarga no válido.');
        }        
    }

    /**
     * Genera el PDF de una factura y retorna el contenido y nombre de archivo (para uso en ZIP)
     */
    protected function generarFacturaPDFZip($id)
    {
        $carbon = new Carbon();
        $data['fecha'] = $carbon;
        $factura = factura::findOrFail($id);
        $data['factura'] = $factura;
        $data['json'] = json_decode($factura->json) ;
        $data["crees"] = $this->obtenerInfoEmpresa();
        $data['montoLetras'] = $this->moneyService->convertirMontoADolares($data["json"]->resumen->totalPagar);
        $data['destinatario'] = isset($data['json']->sujetoExcluido) ? $data['json']->sujetoExcluido : $data['json']->receptor;
        $logoPath = public_path('img/logo_mini_75.jpg');
        if (file_exists($logoPath)) {
            $logoType = pathinfo($logoPath, PATHINFO_EXTENSION);
            $logoData = base64_encode(file_get_contents($logoPath));
            $data['logo_mini_75_base64'] = 'data:image/' . $logoType . ';base64,' . $logoData;
        } else {
            $data['logo_mini_75_base64'] = '';
        }
        $pdf = PDF::loadView('pdf.mh_factura', $data);
        $pdfContent = $pdf->output();
        $nombreArchivo = 'FACTURA_' . ($factura->cliente ? $factura->cliente->nombreCompleto() : 'CLIENTE') . '_' . $factura->id . '.pdf';
        return [
            'content' => $pdfContent,
            'filename' => $nombreArchivo
        ];
    }
}
