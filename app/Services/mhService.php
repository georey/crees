<?php

namespace App\Services;
use App\Models\hacienda\estadoFactura;
use App\Models\hacienda\factura;
use Carbon\Carbon;
use Exception;
use GuzzleHttp\Exception\RequestException;
use Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\Log;
use Illuminate\Support\Facades\Storage;
use Ramsey\Uuid\Uuid;
use App\Services\MoneyService;
use App\Services\PdfService;
use App\Services\OAuthTransportFactory;
use Swift_Mailer;
use Mail;
use PDF;


class mhService
{
    protected $dte;

    protected $moneyService;
    
    protected $pdfService;

    public function __construct(MoneyService $moneyService, PdfService $pdfService)
    {
        $this->dte = Config::get('dte');
        $this->moneyService = $moneyService;
        $this->pdfService = $pdfService;
    }

    function generarSecuencia($value)
    {
        return str_pad($value, 15, '0', STR_PAD_LEFT);
    }

    public function auth()
    {
        $tokenData = session('token_data');

        $now = Carbon::now();
        $credentials = ['user' => $this->dte['user'], 'pwd' => $this->dte['password']];
        if ($tokenData) {
            $fechaGuardada = $tokenData['created_at'];
            $fechaHoy = $now->toDateString();

            if ($fechaGuardada !== $fechaHoy) {
                session()->forget('token_data');
                $client = new \GuzzleHttp\Client();
                $resp = $client->post($this->dte['url_auth'], [
                    'form_params' => $credentials,
                ]);
                $data_result = json_decode($resp->getBody(), true);
                $token = $data_result['body']['token'];
                session([
                    'token_data' => [
                        'token' => $token,
                        'created_at' => $now->toDateString()
                    ]
                ]);
            } else {
                $token = $tokenData['token'];
            }
        } else {
            $client = new \GuzzleHttp\Client();

            $resp = $client->post($this->dte['url_auth'], [
                'form_params' => $credentials,
            ]);
            $data_result = json_decode($resp->getBody(), true);
            $token = $data_result['body']['token'];

            session([
                'token_data' => [
                    'token' => $token,
                    'created_at' => $now->toDateString()
                ]
            ]);
        }

        return $token;

    }

    public function firmarJson($rutaJson, $pass = null, $xml = null)
    {
        // Leer y normalizar el archivo JSON
        $raw = file_get_contents($rutaJson);
        if ($raw === false) {
            throw new \Exception("No se pudo leer el archivo JSON: " . $rutaJson);
        }

        // Quitar BOM UTF-8 si existe
        if (substr($raw, 0, 3) === "\xEF\xBB\xBF") {
            $raw = substr($raw, 3);
        }

        // Normalizar JSON
        $data = json_decode($raw, true);

        // Si sigue siendo string → venía doble serializado
        if (is_string($data)) {
            $data = json_decode($data, true);
        }

        if (!is_array($data)) {
            throw new \Exception("El payload no es JSON válido");
        }

        // Generar el JSON normalizado (igual que en DTEFirmador)
        $payload = json_encode($data, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);

        // Guardar copia antes de firmar para debug
        $outDir = storage_path('signed_dtes');
        @mkdir($outDir, 0755, true);
        $outFile = $outDir . '/antesdefirma-' . basename($rutaJson) . '.json';
        file_put_contents($outFile, $payload);

        // Enviar al servicio de firmado de Hacienda
        $client = new \GuzzleHttp\Client();
        
        try {
            $response = $client->post('http://host.docker.internal:8113/firmardocumento/', [
                'json' => [
                    'nit' => $this->dte['nit'],
                    'dteJson' => $data,  // Enviar el array, no el string
                    'passwordPri' => $this->dte['passwordPri']
                ],
                'timeout' => 30
            ]);

            $responseBody = (string) $response->getBody();
            Log::info('Respuesta del servicio de firmado: ' . $responseBody);

            // Intentar decodificar si es JSON
            $responseData = json_decode($responseBody, true);
            
            if ($responseData && isset($responseData['body'])) {
                // Verificar si body es un string (JWT) o un array (error)
                if (is_string($responseData['body'])) {
                    $jwt = trim($responseData['body']);
                } else if (is_array($responseData['body'])) {
                    // Error del servicio de firmado
                    $errorMsg = 'Error del servicio de firmado: ';
                    if (isset($responseData['body']['mensaje'])) {
                        $errorMsg .= $responseData['body']['mensaje'];
                    }
                    if (isset($responseData['body']['codigo'])) {
                        $errorMsg .= ' (Código: ' . $responseData['body']['codigo'] . ')';
                    }
                    throw new \Exception($errorMsg);
                } else {
                    throw new \Exception("Formato de respuesta del servicio de firmado no reconocido");
                }
            } else {
                $jwt = trim($responseBody);
            }

            if (empty($jwt)) {
                throw new \Exception("El servicio de firmado retornó una respuesta vacía");
            }

            Log::info('JWT extraído: ' . substr($jwt, 0, 100) . '...');

            // Guardar JWT firmado
            $jwtFile = $outDir . '/' . basename($rutaJson) . '.jwt.txt';
            file_put_contents($jwtFile, $jwt);

            return $jwt;

        } catch (\GuzzleHttp\Exception\RequestException $e) {
            $errorMsg = "Error al conectar con el servicio de firmado: " . $e->getMessage();
            if ($e->hasResponse()) {
                $errorMsg .= " - Respuesta: " . (string) $e->getResponse()->getBody();
            }
            throw new \Exception($errorMsg);
        }
    }

    public function enviarJson($json, $secuencia)
    {
        $now = Carbon::now();
        try {
            $jsonDirectory = storage_path('logs/json');
            if (!is_dir($jsonDirectory) && !mkdir($jsonDirectory, 0755, true) && !is_dir($jsonDirectory)) {
                throw new \Exception('No se pudo crear el directorio para los JSON de Hacienda: ' . $jsonDirectory);
            }

            $json_path = $jsonDirectory . '/' . $now->format('YmdHis') . '.json';
            $jsonString = json_encode(
                $json,
                JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES
            );

            if ($jsonString === false) {
                throw new Exception('Error al generar JSON: ' . json_last_error_msg());
            }

            file_put_contents($json_path, $jsonString);

            if ($this->esModoPrueba()) {
                Log::info('MH_DRY_RUN activo: JSON guardado sin autenticar, firmar ni enviar.', ['ruta' => $json_path]);

                return ['dry_run' => true, 'ruta' => $json_path];
            }

            // 3️⃣ Enviar al servicio de recepción
            $token = $this->auth();
            $client = new \GuzzleHttp\Client();
            $jwt = $this->firmarJson($json_path);

            $tipoDte = $json['identificacion']['tipoDte'];
            $wrapperVersion = (int) $json['identificacion']['version'];

            $body = [
                "ambiente" => $this->dte['ambiente'],
                "idEnvio" => $secuencia,
                "version" => $wrapperVersion,
                "tipoDte" => $tipoDte,
                "documento" => $jwt
            ];

            Log::error('body generado');

            file_put_contents(storage_path('signed_dtes/' . $now->format('YmdHis') . '.json'), json_encode($body));
            $response = $client->post($this->dte['url_envio'], [
                'headers' => [
                    'Authorization' => $token,
                    'Accept' => 'application/json'
                ],
                'json' => $body
            ]);

            // 4️⃣ Leer y registrar la respuesta
            $responseBody = (string) $response->getBody();
            $statusCode = $response->getStatusCode();

            Log::info('Código HTTP: ' . $statusCode);
            Log::info('Respuesta de recepción DTE: ' . $responseBody);

            $respuesta = json_decode($responseBody, true);
            if (is_array($respuesta) && isset($respuesta['estado']) && in_array(strtoupper($respuesta['estado']), ['RECHAZADO', 'RECHAZADA'], true)) {
                return ['mh_error' => true, 'response' => $responseBody];
            }

            return $respuesta;
        } catch (RequestException $e) {
            if ($e->hasResponse()) {
                $body = (string) $e->getResponse()->getBody();
                file_put_contents(storage_path('logs/response_error' . $now->format('YmdHis') . '.log'), $body);
                return ['mh_error' => true, 'response' => $body];
            } else {
                Log::error('Error al enviar Json' . $e->getMessage());
                return ['mh_error' => true, 'response' => $e->getMessage()];
            }
        } catch (\Exception $e) {
            Log::error('Error al enviar Json: ' . $e->getMessage());
            return ['mh_error' => true, 'response' => $e->getMessage()];
        }
    }

    /** Guarda la respuesta de error para poder consultarla desde el listado de facturas. */
    private function guardarRespuestaError($mhFactura, array $respuesta)
    {
        $mhFactura->estado = estadoFactura::RECHAZADA;
        $mhFactura->mh_response = isset($respuesta['response']) ? $respuesta['response'] : json_encode($respuesta);
        $mhFactura->save();
    }

    function limpiarString($texto)
    {
        $texto = trim($texto);
        $texto = preg_replace('/\s+/', ' ', $texto);
        $buscar  = array(
            'á','é','í','ó','ú','Á','É','Í','Ó','Ú','ñ','Ñ'
        );
        $reemplazar = array(
            'a','e','i','o','u','A','E','I','O','U','n','N'
        );
        $texto = str_replace($buscar, $reemplazar, $texto);
        $texto = preg_replace('/[^A-Za-z0-9 .,#\-\/]/', '', $texto);
        if (strlen($texto) > 200) {
            $texto = substr($texto, 0, 200);
        }
        return $texto;
    }

    /** Obtiene la versión configurada por tipo sin afectar el comportamiento legado. */
    private function getDteVersion($tipoDte, $version = null)
    {
        if ($version !== null) {
            return (int) $version;
        }

        switch ($tipoDte) {
            case '01': return (int) $this->dte['version_consumidor_final'];
            case '03': return (int) $this->dte['version_credito_fiscal'];
            case '14': return (int) $this->dte['version_sujeto_excluido'];
            default: return (int) $this->dte['version'];
        }
    }

    /** Guarda el JSON para revisión y evita firmado/envío cuando MH_DRY_RUN=true. */
    private function detenerAntesDeFirmarSiEsPrueba($mhFactura, array $documento)
    {
        if (!$this->esModoPrueba()) {
            return false;
        }

        $directorio = storage_path('logs/json');
        if (!is_dir($directorio)) {
            mkdir($directorio, 0755, true);
        }
        $ruta = $directorio . '/preview-' . $mhFactura->id . '-' . date('YmdHis') . '.json';
        file_put_contents($ruta, json_encode($documento, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES));
        Log::info('MH_DRY_RUN activo: JSON generado sin firmar ni enviar.', ['factura_id' => $mhFactura->id, 'ruta' => $ruta]);

        return true;
    }

    private function esModoPrueba()
    {
        return filter_var($this->dte['dry_run'], FILTER_VALIDATE_BOOLEAN);
    }

    private function getDireccionDte($cliente)
    {
        $esManual = !isset($cliente->id) || $cliente->id === null;
        $departamento = $esManual ? $cliente->departamento_codigo : $cliente->departamento->codigo;
        $municipio = $esManual ? $cliente->municipio_codigo : $cliente->municipio->codigo;
        $distrito = $esManual
            ? (isset($cliente->distrito_codigo) ? $cliente->distrito_codigo : null)
            : ($cliente->distrito ? $cliente->distrito->codigo : null);

        if (!$distrito) {
            throw new Exception('El distrito es obligatorio para emitir DTE con la versión configurada.');
        }

        return [
            'departamento' => $departamento,
            'municipio' => $municipio,
            'distrito' => $distrito,
            'complemento' => $this->limpiarString($cliente->direccion)
        ];
    }

    private function getEmisorJsonVigente($incluyeNombreComercial = true)
    {
        $emisor = [
            'nit' => $this->dte['nit'],
            'nrc' => $this->dte['nrc'],
            'nombre' => $this->dte['nombre'],
            'codActividad' => $this->dte['cod_actividad_economica'],
            'descActividad' => $this->dte['actividad_economica'],
            'direccion' => [
                'departamento' => $this->dte['departamento'],
                'municipio' => $this->dte['municipio'],
                'distrito' => $this->dte['distrito'],
                'complemento' => $this->dte['direccion']
            ],
            'telefono' => $this->dte['telefono'],
            'correo' => $this->dte['correo'],
            'codEstable' => 'M001',
            'codPuntoVenta' => 'P001'
        ];

        if (empty($emisor['direccion']['distrito'])) {
            throw new Exception('MH_DISTRITO es obligatorio para emitir DTE con la versión configurada.');
        }
        if ($incluyeNombreComercial) {
            $emisor['nombreComercial'] = $this->dte['nombre_comercial'];
        }

        return $emisor;
    }

    private function aplicarDatosPagoDte(array $documento, $cliente)
    {
        $condicion = isset($cliente->condicion_operacion) ? (int) $cliente->condicion_operacion : 1;
        $codigo = isset($cliente->codigo_forma_pago) && $cliente->codigo_forma_pago !== ''
            ? $cliente->codigo_forma_pago : '01';
        $esCredito = $condicion === 2;
        $plazo = $esCredito && !empty($cliente->plazo_pago) ? $cliente->plazo_pago : null;
        $periodo = $esCredito && !empty($cliente->periodo_pago) ? (int) $cliente->periodo_pago : null;

        $documento['resumen']['condicionOperacion'] = $condicion;
        $documento['resumen']['pagos'] = [[
            'codigo' => $codigo,
            'montoPago' => round((float) $documento['resumen']['totalPagar'], 2),
            'referencia' => !empty($cliente->referencia_pago) ? $cliente->referencia_pago : null,
            'plazo' => $plazo,
            'periodo' => $periodo
        ]];

        return $documento;
    }

    /** JSON 01 por versión. El switch concentra exclusivamente la selección de versión. */
    private function getConsumidorFinalJsonByVersion($version, array $documento, $cliente)
    {
        switch ((int) $version) {
            case 2:
                $documento['identificacion']['version'] = 2;
                $documento['emisor'] = $this->getEmisorJsonVigente(true);
                $documento['receptor']['tipoDocumento'] = $cliente->tipo_documento ?: '13';
                $documento['receptor']['numDocumento'] = preg_replace('/[^0-9A-Za-z]/', '', $cliente->num_documento ?: $cliente->dui);
                $documento['receptor']['direccion'] = $this->getDireccionDte($cliente);
                unset($documento['emisor']['tipoEstablecimiento'], $documento['emisor']['codEstableMH'], $documento['emisor']['codPuntoVentaMH']);
                $documento['resumen']['ivaRete'] = isset($documento['resumen']['ivaRete1']) ? $documento['resumen']['ivaRete1'] : 0.00;
                $documento['resumen']['observaciones'] = !empty($cliente->observaciones_dte) ? $cliente->observaciones_dte : null;
                unset($documento['resumen']['ivaRete1'], $documento['resumen']['reteRenta'], $documento['extension']);
                return $this->aplicarDatosPagoDte($documento, $cliente);
            default:
                return $documento;
        }
    }

    /** JSON 03 por versión. */
    private function getCreditoFiscalJsonByVersion($version, array $documento, $cliente)
    {
        switch ((int) $version) {
            case 4:
                $documento['identificacion']['version'] = 4;
                $documento['emisor'] = $this->getEmisorJsonVigente(true);
                $documento['receptor']['direccion'] = $this->getDireccionDte($cliente);
                $documento['resumen']['ivaPerci'] = isset($documento['resumen']['ivaPerci1']) ? $documento['resumen']['ivaPerci1'] : 0.00;
                $documento['resumen']['ivaRete'] = isset($documento['resumen']['ivaRete1']) ? $documento['resumen']['ivaRete1'] : 0.00;
                $documento['resumen']['observaciones'] = !empty($cliente->observaciones_dte) ? $cliente->observaciones_dte : null;
                unset($documento['resumen']['ivaPerci1'], $documento['resumen']['ivaRete1'], $documento['resumen']['reteRenta'], $documento['extension']);
                return $this->aplicarDatosPagoDte($documento, $cliente);
            default:
                return $documento;
        }
    }

    /** JSON 14 por versión. */
    private function getSujetoExcluidoJsonByVersion($version, array $documento, $cliente)
    {
        switch ((int) $version) {
            case 2:
                $documento['identificacion']['version'] = 2;
                $documento['emisor'] = $this->getEmisorJsonVigente(false);
                $documento['receptor'] = isset($documento['sujetoExcluido']) ? $documento['sujetoExcluido'] : $documento['receptor'];
                $documento['receptor']['tipoDocumento'] = $cliente->tipo_documento ?: $documento['receptor']['tipoDocumento'];
                $documento['receptor']['numDocumento'] = preg_replace('/[^0-9A-Za-z]/', '', $cliente->num_documento ?: $documento['receptor']['numDocumento']);
                $documento['receptor']['direccion'] = $this->getDireccionDte($cliente);
                $documento['resumen']['observaciones'] = !empty($cliente->observaciones_dte) ? $cliente->observaciones_dte : null;
                unset($documento['sujetoExcluido'], $documento['resumen']['ivaRete1']);
                return $this->aplicarDatosPagoDte($documento, $cliente);
            default:
                return $documento;
        }
    }

    /** JSON de contingencia por versión. */
    private function getContingenciaJsonByVersion($version, array $documento)
    {
        switch ((int) $version) {
            case 4:
                $documento['identificacion']['version'] = 4;
                $documento['emisor']['codPuntoVentaMH'] = isset($documento['emisor']['codPuntoVenta'])
                    ? $documento['emisor']['codPuntoVenta']
                    : null;
                unset($documento['emisor']['codPuntoVenta']);
                return $documento;
            default:
                return $documento;
        }
    }

    public function generarFactura($cliente, $descripciones, $cantidades, $precios, $tipo, $unidades, $descuento, $no_suj, $exenta, $version = null)
    {

        $now = Carbon::now();

        $fecha_emision = $now->format('Y-m-d');
        $hora_emision = $now->format('H:i:s');
        $tipoDte = "01";
        $version = $this->getDteVersion($tipoDte, $version);
        $secuencia = $this->generarSecuencia(factura::secuencia(1));

        $numero_control = 'DTE-' . $tipoDte . '-' . $this->dte['numero_establecimiento'] . '-' . $secuencia;
        $codigo_generacion = strtoupper(Uuid::uuid4()->toString());

        $identificacion = [
            'version' => $version,
            'ambiente' => $this->dte['ambiente'],
            'tipoDte' => $tipoDte,
            'numeroControl' => $numero_control,
            'codigoGeneracion' => $codigo_generacion,
            "tipoModelo" => 1,
            "tipoOperacion" => 1,
           
            'fecEmi' => $fecha_emision,
            'horEmi' => $hora_emision,
            'tipoMoneda' => $this->dte['tipo_moneda'],
            "tipoContingencia" => null,
            "motivoContin"     => null,
        ];



        //Emisor
        $direccion_emisor = [
            'departamento' => $this->dte['departamento'],
            'municipio' => $this->dte['municipio'],
            'complemento' => $this->dte['direccion']
        ];

        $emisor = [
            'nit' => $this->dte['nit'],
            'nrc' => $this->dte['nrc'],
            'nombre' => $this->dte['nombre'],
            'nombreComercial' => $this->dte['nombre_comercial'],
            'codActividad' => $this->dte['cod_actividad_economica'],
            "tipoEstablecimiento" => "01",
            "descActividad" => $this->dte['actividad_economica'],
            'direccion' => $direccion_emisor,
            'telefono' => $this->dte['telefono'],
            'correo' => $this->dte['correo'],
            "codEstableMH"=>"M001",
            "codEstable"=>"M001",
            "codPuntoVentaMH"=>"P001",
            "codPuntoVenta"=>"P001"

        ];

        //Receptor
        $direccion = [
            'departamento' => $cliente->departamento->codigo,
            'municipio' => $cliente->municipio->codigo,
            'complemento' => $this->limpiarString($cliente->direccion)
        ];

        $receptor = [
            "tipoDocumento" => "36",
            "numDocumento" => str_replace('-', '', $cliente->dui),
            'nrc' => null,
            // 'nrc' => str_replace('-', '', $cliente->nrc),
            'nombre' => $cliente->nombreCompleto(),
            'direccion' => $direccion,
            'telefono' => $cliente->telefono,
            'correo' => ($cliente->correo !== null) ? $cliente->correo : $this->dte['correo'],
            "codActividad" => null,
            "descActividad" => null
        ];

        //Cuerpo
        $cuerpo = array();
        $apendice = array();

        $totalDescuentoNosujeto = 0.00;
        $totalDescuentoExento   = 0.00;
        $totalDescuentoGravado  = 0.00;

        $totalNoSujeto = 0.00;
        $totalExenta   = 0.00;
        $totalGravada  = 0.00; // BASE sin IVA
        $totalIVA      = 0.00;
        $totalNoGravado = 0.00;

        $numItemCuerpo = 1; // Contador separado para items del cuerpo

        for ($i = 0; $i < count($descripciones); $i++) {

            $precio   = round((float)$precios[$i], 6);
            $cantidad = (int)$cantidades[$i];
            $subtotal = round($precio * $cantidad, 6);

            $noSuj   = round((float)$no_suj[$i], 6);
            $exenta  = round((float)$exenta[$i], 6);

            // Si es capital (no sujeto), usar noGravado en lugar de ventaNoSuj
            $noGravado = 0.00;
            if ($noSuj > 0 && $subtotal == 0) {
                // Para noGravado, el precio unitario debe ser 0 y el total va en noGravado
                $noGravado = $noSuj;
                $noSuj = 0.00; // No usar ventaNoSuj para capital
            }

            // =========================
            // IVA INCLUIDO EN GRAVADOS
            // =========================
            if ($subtotal > 0 && $noSuj == 0 && $exenta == 0 && $noGravado == 0) {

                // Precio incluye IVA - ventaGravada lleva el precio completo
                $ventaGravadaItem = $subtotal;
                $baseParaIva = round($subtotal / 1.13, 6);
                $ivaItem = round($subtotal - $baseParaIva, 6);

            } else {
                $ventaGravadaItem = 0.00;
                $ivaItem     = 0.00;
            }

            $item = array(
                'numItem'          => $numItemCuerpo,
                'tipoItem'         => $tipo[$i],
                'numeroDocumento'  => null,
                'codigo'           => strtoupper(substr($descripciones[$i], 0, 20)),
                'cantidad'         => $cantidad,
                'uniMedida'        => $unidades[$i],
                'descripcion'      => $descripciones[$i],

                // Valores unitarios
                'precioUni'        => $precio,
                'montoDescu'       => round((float)$descuento[$i], 6),

                // Ventas
                'ventaNoSuj'       => $noSuj,
                'ventaExenta'      => $exenta,
                'ventaGravada'     => $ventaGravadaItem,

                // Campos espejo requeridos
                'noGravado'        => $noGravado,
                'psv'              => 0,               
                'ivaItem'          => $ivaItem,
                'codTributo'       => null,
                'tributos'         => null
                );

            $cuerpo[] = $item;
            $numItemCuerpo++;

            // =========================
            // ACUMULADOS
            // =========================
            if ($ventaGravadaItem > 0) {
                $totalDescuentoGravado += (float)$descuento[$i];
            }
            if ($noSuj > 0) {
                $totalDescuentoNosujeto += (float)$descuento[$i];
            }
            if ($exenta > 0) {
                $totalDescuentoExento += (float)$descuento[$i];
            }

            $totalNoSujeto += $noSuj;
            $totalExenta   += $exenta;
            $totalGravada  += $ventaGravadaItem;
            $totalIVA      += $ivaItem;
            $totalNoGravado += $noGravado;
        }

        // =========================
        // TOTALES GENERALES
        // =========================
        // subTotalVentas NO incluye noGravado según el estándar del MH
        $subTotalVentas = round($totalNoSujeto + $totalExenta + $totalGravada, 6);
        $totalDescuento = round($totalDescuentoNosujeto + $totalDescuentoExento + $totalDescuentoGravado, 6);

        // montoTotalOperacion NO incluye noGravado (es el total de ventas gravables)
        $montoTotalOperacion = round($subTotalVentas - $totalDescuento, 6);
        
        // totalPagar SÍ incluye noGravado (total final a pagar)
        $totalPagar = round($montoTotalOperacion + $totalNoGravado, 6);

        // =========================
        // RESUMEN (CORRECTO MH)
        // =========================
        $resumen = array(            
            "tributos"            => [],
            'totalNoSuj'          => round($totalNoSujeto, 2),
            'totalExenta'         => round($totalExenta, 2),
            'totalGravada'        => round($totalGravada, 2),

            'subTotalVentas'      => round($subTotalVentas, 2),

            'descuNoSuj'          => round($totalDescuentoNosujeto, 2),
            'descuExenta'         => round($totalDescuentoExento, 2),
            'descuGravada'        => round($totalDescuentoGravado, 2),

            'porcentajeDescuento' => round($subTotalVentas > 0 ? ($totalDescuento / $subTotalVentas) * 100 : 0, 2),
            'totalDescu'          => round($totalDescuento, 2),

            'subTotal'            => round($subTotalVentas, 2),

            'reteRenta'           => 0.00,
            'ivaRete1'            => 0.00,

            'totalIva'            => round($totalIVA, 2),

            'montoTotalOperacion' => round($montoTotalOperacion, 2),
            'totalPagar'          => round($totalPagar, 2),

            'saldoFavor'          => 0.00,

            'totalLetras'         => $this->moneyService->convertirMontoADolares($totalPagar),

            'condicionOperacion'  => 1, // Contado

            'pagos' => array(
                array(
                    'codigo'     => '01', // Efectivo
                    'montoPago'  => round($totalPagar, 2),
                    'referencia' => null,
                    'plazo'      => null,
                    'periodo'    => null
                )
            ),

            'numPagoElectronico' => '',
            "totalNoGravado"=> round($totalNoGravado, 2)
        );



        $factura = [
            'identificacion' => $identificacion,
            'emisor' => $emisor,
            'receptor' => $receptor,
            'cuerpoDocumento' => $cuerpo,
            'resumen' => $resumen,
            "documentoRelacionado"=> null,
            "otrosDocumentos"=> null,
            "ventaTercero"=> null,
            "extension"=> null,
            "apendice"=> count($apendice) > 0 ? $apendice : null
        ];

        $factura = $this->getConsumidorFinalJsonByVersion($version, $factura, $cliente);

        $jsonString = json_encode($factura);
        $mh_factura = factura::create(["cliente_id" => $cliente->id, "estado" => estadoFactura::CREADA, "numero_control" => $numero_control, "codigo_generacion" => $codigo_generacion, "json" => $jsonString, "tipo_dte" => 1, "version_dte" => $version]);
        if ($this->detenerAntesDeFirmarSiEsPrueba($mh_factura, $factura)) {
            return $mh_factura;
        }
        Log::error('inciando enviar json');
        $jsonResponse = $this->enviarJson($factura, (int) $secuencia);
        Log::error('finalizando enviar json');
        if (isset($jsonResponse['dry_run']) && $jsonResponse['dry_run']) {
            return $mh_factura;
        }
        if (isset($jsonResponse['mh_error']) && $jsonResponse['mh_error']) {
            $this->guardarRespuestaError($mh_factura, $jsonResponse);
            return $mh_factura;
        }
        if ($jsonResponse) {
            $mh_factura->estado = estadoFactura::CERTIFICADA;
            // Guardar respuesta del MH pero mantener JSON original para PDF
            $mh_factura->respuesta_mh = json_encode($jsonResponse);
            // Guardar sello de recepción para anulaciones futuras
            if (isset($jsonResponse['selloRecibido'])) {
                $mh_factura->sello_recepcion = $jsonResponse['selloRecibido'];
            }
        } else {
            $mh_factura->estado = estadoFactura::RECHAZADA;
        }
        $mh_factura->save();
        
        // Enviar correo si la factura fue certificada
        if ($mh_factura->estado == estadoFactura::CERTIFICADA) {
            $this->enviarCorreoFactura($mh_factura);
        }
        
        return $mh_factura;
    }

    public function enviarCorreoFactura($factura)
    {
        try {
            $carbon = new Carbon();
            $logoPath = public_path('img/logo_mini_75.jpg');
            if (file_exists($logoPath)) {
                $logoType = pathinfo($logoPath, PATHINFO_EXTENSION);
                $logoData = base64_encode(file_get_contents($logoPath));
                $data['logo_mini_75_base64'] = 'data:image/' . $logoType . ';base64,' . $logoData;
            } else {
                $data['logo_mini_75_base64'] = '';
            }
            $data['fecha'] = $carbon;
            $data['factura'] = $factura;
            $data['json'] = json_decode($factura->json);
            $data["crees"] = [
                'nombre' => $this->dte['nombre'],
                'telefono' => $this->dte['telefono'],
                'direccion' => [
                    'departamento' => $this->dte['departamento'],
                    'municipio' => $this->dte['municipio'],
                    'complemento' => $this->dte['direccion']
                ],
                'actividad_economica' => $this->dte['actividad_economica'],
                'correo' => $this->dte['correo']
            ];
            $data['montoLetras'] = $this->moneyService->convertirMontoADolares($data["json"]->resumen->totalPagar);
            $data['destinatario'] = isset( $data['json'] ->sujetoExcluido) ?  $data['json'] ->sujetoExcluido :  $data['json'] ->receptor;
            
            $pdf = PDF::loadView('pdf.mh_factura', $data);
            
            // Para sujeto excluido o crédito fiscal, usar correo del JSON; para otros, usar correo del cliente
            $tipoDte = $data['json']->identificacion->tipoDte;
            if ($tipoDte == '14' || $tipoDte == '03') {
                // Usar correo del destinatario (del formulario)
                $correo = $data['destinatario']->correo;
            } else {
                // Usar correo del cliente de base de datos
                $correo = ($factura->cliente && $factura->cliente->correo) ? $factura->cliente->correo : $this->dte['correo'];
            }
            $bccCorreo = $this->dte['correo'];
            $pdfContent = $pdf->output();
            $jsonContent = $factura->json;
            
            Mail::send('emails.factura', $data, function ($message) use ($pdfContent, $jsonContent, $correo, $bccCorreo) {
                $message->to($correo)
                        ->bcc($bccCorreo)
                        ->subject('Servicios crediticios de El Salvador')
                        ->attachData($pdfContent, 'factura.pdf', [
                            'mime' => 'application/pdf',
                        ])
                        ->attachData($jsonContent, 'factura.json', [
                            'mime' => 'application/json',
                        ]);
            });
            
            // Cambiar estado a CLIENTE después de enviar correo exitosamente
            $factura->estado = estadoFactura::CLIENTE;
            $factura->save();
            
            Log::info('Correo enviado exitosamente para factura: ' . $factura->id);
        } catch (\Exception $e) {
            Log::error('Error al enviar correo para factura ' . $factura->id . ': ' . $e->getMessage());
        }
    }

    public function generarFacturaCustom($cliente, $descripciones, $cantidades, $precios, $tipo, $unidades, $descuento, $no_suj, $exenta, $tipoDte, $retieneRenta,$domiciliado, $version = null)
    {
        Log::info('=== INICIO generarFacturaCustom ===');
        Log::info('TipoDte: ' . $tipoDte);
        Log::info('Descripciones recibidas: ' . json_encode($descripciones));
        Log::info('Cantidades recibidas: ' . json_encode($cantidades));
        Log::info('Precios recibidos: ' . json_encode($precios));
        Log::info('Tipos recibidos: ' . json_encode($tipo));
        Log::info('Unidades recibidas: ' . json_encode($unidades));
        Log::info('Count descripciones: ' . count($descripciones));
        
        $now = Carbon::now();

        $fecha_emision = $now->format('Y-m-d');
        $hora_emision = $now->format('H:i:s');
        $secuencia = $this->generarSecuencia(factura::secuencia((int)$tipoDte));

        $numero_control = 'DTE-' . $tipoDte . '-' . $this->dte['numero_establecimiento'] . '-' . $secuencia;
        $codigo_generacion = strtoupper(Uuid::uuid4()->toString());

        $version = $this->getDteVersion($tipoDte, $version);

        $identificacion = [
            'version' => $version,
            'ambiente' => $this->dte['ambiente'],
            'tipoDte' => $tipoDte,
            'numeroControl' => $numero_control,
            'codigoGeneracion' => $codigo_generacion,
            "tipoModelo" => 1,
            "tipoOperacion" => 1,
            'fecEmi' => $fecha_emision,
            'horEmi' => $hora_emision,
            'tipoMoneda' => $this->dte['tipo_moneda'],
            "tipoContingencia" => null,
            "motivoContin" => null,
        ];

        // Emisor
        $direccion_emisor = [
            'departamento' => $this->dte['departamento'],
            'municipio' => $this->dte['municipio'],
            'complemento' => $this->dte['direccion']
        ];

        // Emisor - estructura diferente según tipo de DTE
        if ($tipoDte == '14') {
            // Sujeto Excluido - sin nombreComercial ni tipoEstablecimiento
            $emisor = [
                'nit' => $this->dte['nit'],
                'nrc' => $this->dte['nrc'],
                'nombre' => $this->dte['nombre'],
                'codActividad' => $this->dte['cod_actividad_economica'],
                "descActividad" => $this->dte['actividad_economica'],
                'direccion' => $direccion_emisor,
                'telefono' => $this->dte['telefono'],
                'correo' => $this->dte['correo'],
                "codEstableMH" => "M001",
                "codEstable" => "M001",
                "codPuntoVentaMH" => "P001",
                "codPuntoVenta" => "P001"
            ];
        } else {
            // Crédito Fiscal y otros - con todos los campos
            $emisor = [
                'nit' => $this->dte['nit'],
                'nrc' => $this->dte['nrc'],
                'nombre' => $this->dte['nombre'],
                'nombreComercial' => $this->dte['nombre_comercial'],
                'codActividad' => $this->dte['cod_actividad_economica'],
                "tipoEstablecimiento" => "01",
                "descActividad" => $this->dte['actividad_economica'],
                'direccion' => $direccion_emisor,
                'telefono' => $this->dte['telefono'],
                'correo' => $this->dte['correo'],
                "codEstableMH" => "M001",
                "codEstable" => "M001",
                "codPuntoVentaMH" => "P001",
                "codPuntoVenta" => "P001"
            ];
        }

        // Receptor - Para crédito fiscal (03)
        // Verificar si el cliente es un objeto de base de datos o un objeto manual
        $esClienteManual = !isset($cliente->id) || $cliente->id === null;
        
        if (!$esClienteManual) {
            // Cliente de base de datos - usar estructura original
            $direccion = [
                'departamento' => $cliente->departamento->codigo,
                'municipio' => $cliente->municipio->codigo,
                'complemento' => $this->limpiarString($cliente->direccion)
            ];
            $nombreCompleto = $cliente->nombreCompleto();
            $nit = str_replace('-', '', $cliente->nit ? $cliente->nit : $cliente->dui);
            $nrc = str_replace('-', '', $cliente->nrc ? $cliente->nrc : '');
            $telefono = $cliente->telefono;
            $correo = ($cliente->correo !== null) ? $cliente->correo : $this->dte['correo'];
            $codActividad = $cliente->cod_actividad_economica ? $cliente->cod_actividad_economica : '71102';
            $descActividad = $cliente->desc_actividad_economica ? $cliente->desc_actividad_economica : 'Servicios de ingenieria';
        } else {
            // Cliente manual del formulario
            $direccion = [
                'departamento' => isset($cliente->departamento_codigo) ? $cliente->departamento_codigo : '06',
                'municipio' => isset($cliente->municipio_codigo) ? $cliente->municipio_codigo : '14',
                'complemento' => $this->limpiarString(isset($cliente->direccion) ? $cliente->direccion : 'San Salvador')
            ];
            $nombreCompleto = trim($cliente->nombre . ' ' . $cliente->apellido);
            $nit = str_replace('-', '', $cliente->nit ? $cliente->nit : '');
            $nrc = str_replace('-', '', $cliente->nrc ? $cliente->nrc : '');
            $telefono = $cliente->telefono ? $cliente->telefono : '0000-0000';
            $correo = $cliente->correo ? $cliente->correo : $this->dte['correo'];
            
            // Obtener actividad económica desde el formulario o usar default
            if (isset($cliente->cod_actividad_economica) && $cliente->cod_actividad_economica) {
                $codActividad = $cliente->cod_actividad_economica;
                // Buscar descripción en la tabla
                $actividadEconomica = \App\Models\catalogos\mh_actividad_economica::where('codigo', $codActividad)->first();
                $descActividad = $actividadEconomica ? $actividadEconomica->descripcion : 'Servicios de ingenieria';
            } else {
                $codActividad = null;
                $descActividad = null;
            }
        }

        if ($direccion['departamento'] === '00') {
            $direccion['municipio'] = $direccion['departamento'];
        }

        // Estructura diferente según el tipo de DTE
        if ($tipoDte == '03') {
            // Crédito Fiscal
            $receptor = [
                'nit' => $nit,
                'nrc' => $nrc,
                'nombre' => $nombreCompleto,
                'codActividad' => $codActividad,
                'descActividad' => $descActividad,
                'nombreComercial' => null,
                'direccion' => $direccion,
                'telefono' => $telefono,
                'correo' => $correo
            ];
        } elseif ($tipoDte == '14') {
            // Sujeto Excluido - Detectar tipo de documento por longitud
            $numDocumentoLimpio = preg_replace('/[^0-9]/', '', $nit); // Eliminar guiones y espacios
            $tipoDocumento = strlen($numDocumentoLimpio) == 14 ? "36" : "13"; // NIT: 14 dígitos, DUI: 9 dígitos
            
            $receptor = [
                "tipoDocumento" => $tipoDocumento,
                "numDocumento" => $numDocumentoLimpio,
                'nombre' => $nombreCompleto,
                'codActividad' => $codActividad,
                'descActividad' => $descActividad,
                'direccion' => $direccion,
                'telefono' => $telefono,
                'correo' => $correo
            ];
        } else {
            // Factura de consumidor final y otros
            $receptor = [
                "tipoDocumento" => "36",
                "numDocumento" => $nit,
                'nrc' => null,
                'nombre' => $nombreCompleto,
                'direccion' => $direccion,
                'telefono' => $telefono,
                'correo' => $correo,
                "codActividad" => null,
                "descActividad" => null
            ];
        }

        // Cuerpo
        $cuerpo = array();
        $apendice = array();

        $totalDescuentoNosujeto = 0.00;
        $totalDescuentoExento = 0.00;
        $totalDescuentoGravado = 0.00;

        $totalNoSujeto = 0.00;
        $totalExenta = 0.00;
        $totalGravada = 0.00;
        $totalIVA = 0.00;
        $totalNoGravado = 0.00;

        $numItemCuerpo = 1;

        Log::info('Iniciando loop de items. Total items: ' . count($descripciones));
        
        for ($i = 0; $i < count($descripciones); $i++) {
            Log::info('Procesando item #' . $i);
            Log::info('  Descripcion[$i]: ' . (isset($descripciones[$i]) ? $descripciones[$i] : 'NO EXISTE'));
            Log::info('  Precio[$i]: ' . (isset($precios[$i]) ? $precios[$i] : 'NO EXISTE'));
            Log::info('  Cantidad[$i]: ' . (isset($cantidades[$i]) ? $cantidades[$i] : 'NO EXISTE'));
            Log::info('  Tipo[$i]: ' . (isset($tipo[$i]) ? $tipo[$i] : 'NO EXISTE'));
            Log::info('  Unidad[$i]: ' . (isset($unidades[$i]) ? $unidades[$i] : 'NO EXISTE'));
            Log::info('  Descuento[$i]: ' . (isset($descuento[$i]) ? $descuento[$i] : 'NO EXISTE'));
            
            // Validar que todos los índices existan
            if (!isset($descripciones[$i]) || !isset($precios[$i]) || !isset($cantidades[$i]) || 
                !isset($tipo[$i]) || !isset($unidades[$i]) || !isset($descuento[$i])) {
                Log::warning('Saltando item #' . $i . ' - Faltan datos requeridos');
                continue; // Saltar este item si faltan datos
            }
            
            Log::info('Item #' . $i . ' pasó validación de datos');

            $precio = round((float)$precios[$i], 6);
            $cantidad = (int)$cantidades[$i];
            $subtotal = round($precio * $cantidad, 6);

            $noSuj = isset($no_suj[$i]) ? round((float)$no_suj[$i], 6) : 0.00;
            $exemptaItem = isset($exenta[$i]) ? round((float)$exenta[$i], 6) : 0.00;

            // Si es capital (no sujeto), usar noGravado
            $noGravado = 0.00;
            if ($noSuj > 0 && $subtotal == 0) {
                $noGravado = $noSuj;
                $noSuj = 0.00;
            }

            // IVA INCLUIDO EN GRAVADOS
            if ($subtotal > 0 && $noSuj == 0 && $exemptaItem == 0 && $noGravado == 0) {
                $baseParaIva = round($subtotal / 1.13, 6);
                $ventaGravadaItem = $baseParaIva;
                $ivaItem = round($subtotal - $baseParaIva, 6);
            } else {
                $ventaGravadaItem = 0.00;
                $ivaItem = 0.00;
            }

            // Estructura de item según el tipo de DTE
            if ($tipoDte == '03') {
                // Crédito Fiscal
                $item = array(
                    'numItem' => $numItemCuerpo,
                    'tipoItem' => (int)$tipo[$i],
                    'numeroDocumento' => null,
                    'codigo' => null,
                    'codTributo' => null,
                    'cantidad' => $cantidad,
                    'uniMedida' => 99,
                    'descripcion' => $descripciones[$i],
                    'precioUni' => $baseParaIva,
                    'montoDescu' => round((float)$descuento[$i], 6),
                    'ventaNoSuj' => $noSuj,
                    'ventaExenta' => $exemptaItem,
                    'ventaGravada' => $ventaGravadaItem,
                    'tributos' => $ventaGravadaItem > 0 ? ['20'] : null,
                    'noGravado' => $noGravado,
                    'psv' => 0.0
                );
            } elseif ($tipoDte == '14') {
                // Sujeto Excluido - estructura simplificada
                $item = array(
                    'numItem' => $numItemCuerpo,
                    'tipoItem' => (int)$tipo[$i],
                    'cantidad' => (float)$cantidad,
                    'codigo' => null,
                    'uniMedida' => (int)$unidades[$i],
                    'descripcion' => $descripciones[$i],
                    'precioUni' => (float)$precio,
                    'montoDescu' => round((float)$descuento[$i], 6),
                    'compra' => round($subtotal - (float)$descuento[$i], 6)
                );
            } else {
                // Factura de consumidor final y otros
                $item = array(
                    'numItem' => $numItemCuerpo,
                    'tipoItem' => $tipo[$i],
                    'numeroDocumento' => null,
                    'codigo' => strtoupper(substr($descripciones[$i], 0, 20)),
                    'cantidad' => $cantidad,
                    'uniMedida' => $unidades[$i],
                    'descripcion' => $descripciones[$i],
                    'precioUni' => $precio,
                    'montoDescu' => round((float)$descuento[$i], 6),
                    'ventaNoSuj' => $noSuj,
                    'ventaExenta' => $exemptaItem,
                    'ventaGravada' => $ventaGravadaItem,
                    'noGravado' => $noGravado,
                    'psv' => 0,
                    'ivaItem' => $ivaItem,
                    'codTributo' => null,
                    'tributos' => null
                );
            }

            $cuerpo[] = $item;
            Log::info('Item agregado al cuerpo. NumItem: ' . $numItemCuerpo . ', Descripcion: ' . $item['descripcion']);
            $numItemCuerpo++;

            // Acumulados
            if ($ventaGravadaItem > 0) {
                $totalDescuentoGravado += (float)$descuento[$i];
            }
            if ($noSuj > 0) {
                $totalDescuentoNosujeto += (float)$descuento[$i];
            }
            if ($exemptaItem > 0) {
                $totalDescuentoExento += (float)$descuento[$i];
            }

            $totalNoSujeto += $noSuj;
            $totalExenta += $exemptaItem;
            $totalGravada += $ventaGravadaItem;
            $totalIVA += $ivaItem;
            $totalNoGravado += $noGravado;
        }
        
        Log::info('Loop finalizado. Total items en cuerpo: ' . count($cuerpo));
        Log::info('cuerpoDocumento: ' . json_encode($cuerpo));

        // Totales generales
        $subTotalVentas = round($totalNoSujeto + $totalExenta + $totalGravada, 6);
        $totalDescuento = round($totalDescuentoNosujeto + $totalDescuentoExento + $totalDescuentoGravado, 6);
        
        // Para CCF, montoTotalOperacion incluye IVA; para otros, no
        if ($tipoDte == '03') {
            $montoTotalOperacion = round($subTotalVentas - $totalDescuento + $totalIVA, 6);
            $totalPagar = round($montoTotalOperacion + $totalNoGravado, 6);
        } else {
            $montoTotalOperacion = round($subTotalVentas - $totalDescuento, 6);
            $totalPagar = round($montoTotalOperacion + $totalIVA + $totalNoGravado, 6);
        }

        // Resumen según tipo de DTE
        if ($tipoDte == '14') {
            // Resumen simplificado para Sujeto Excluido
            $totalCompra = round($totalPagar, 6);
            $porcentajeRenta = $domiciliado == "domiciliado" ? 0.1 : 0.2;
            $renta = $retieneRenta ? round($totalCompra * $porcentajeRenta, 2) : 0.00;
            $resumen = array(
                'totalCompra' => $totalCompra,
                'descu' => round($totalDescuento, 6),
                'totalDescu' => round($totalDescuento, 6),
                'subTotal' => $totalCompra,
                'ivaRete1' => 0.00,
                'reteRenta' => $renta,
                'totalPagar' => $totalCompra-$renta,
                'totalLetras' => $this->moneyService->convertirMontoADolares($totalCompra-$renta),
                'condicionOperacion' => 1,
                'pagos' => null,
                'observaciones' => ""
            );
        } else {
            // Resumen para Crédito Fiscal y Factura
            $tributos = [];
            if ($tipoDte == '03' && $totalIVA > 0) {
                // Para crédito fiscal, agregar tributo del IVA
                $tributos[] = array(
                    'codigo' => '20',
                    'descripcion' => 'Impuesto al Valor Agregado 13%',
                    'valor' => round($totalIVA, 2)
                );
            }

            $resumen = array(
                'totalNoSuj' => round($totalNoSujeto, 2),
                'totalExenta' => round($totalExenta, 2),
                'totalGravada' => round($totalGravada, 2),
                'subTotalVentas' => round($subTotalVentas, 2),
                'descuNoSuj' => round($totalDescuentoNosujeto, 2),
                'descuExenta' => round($totalDescuentoExento, 2),
                'descuGravada' => round($totalDescuentoGravado, 2),
                'porcentajeDescuento' => round($subTotalVentas > 0 ? ($totalDescuento / $subTotalVentas) * 100 : 0, 2),
                'totalDescu' => round($totalDescuento, 2),
                'tributos' => count($tributos) > 0 ? $tributos : null,
                'subTotal' => round($subTotalVentas, 2),
                'ivaPerci1' => 0.00,
                'ivaRete1' => 0.00,
                'reteRenta' => 0.00,
                'montoTotalOperacion' => round($montoTotalOperacion, 2),
                'totalNoGravado' => round($totalNoGravado, 2),
                'totalPagar' => round($totalPagar, 2),
                'totalLetras' => $this->moneyService->convertirMontoADolares($totalPagar),
                'saldoFavor' => 0.00,
                'condicionOperacion' => 1,
                'pagos' => array(
                    array(
                        'codigo' => '01',
                        'montoPago' => round($totalPagar, 2),
                        'referencia' => null,
                        'plazo' => null,
                        'periodo' => null
                    )
                ),
                'numPagoElectronico' => null
            );
            
            // Para factura (no crédito fiscal), agregar totalIva
            if ($tipoDte != '03') {
                $resumen['totalIva'] = round($totalIVA, 2);
            }
        }

        // Construir documento según tipo de DTE
        if ($tipoDte == '14') {
            // Factura de Sujeto Excluido - usar "sujetoExcluido" en lugar de "receptor"
            $factura = [
                'identificacion' => $identificacion,
                'emisor' => $emisor,
                'sujetoExcluido' => $receptor,
                'cuerpoDocumento' => $cuerpo,
                'resumen' => $resumen,
                "apendice" => count($apendice) > 0 ? $apendice : null
            ];
        } else {
            // Crédito Fiscal y Factura - usar "receptor"
            $factura = [
                'identificacion' => $identificacion,
                'emisor' => $emisor,
                'receptor' => $receptor,
                'cuerpoDocumento' => $cuerpo,
                'resumen' => $resumen,
                "documentoRelacionado" => null,
                "otrosDocumentos" => null,
                "ventaTercero" => null,
                "extension" => null,
                "apendice" => count($apendice) > 0 ? $apendice : null
            ];
        }

        if ($tipoDte == '03') {
            $factura = $this->getCreditoFiscalJsonByVersion($version, $factura, $cliente);
        } elseif ($tipoDte == '14') {
            $factura = $this->getSujetoExcluidoJsonByVersion($version, $factura, $cliente);
        } elseif ($tipoDte == '01') {
            $factura = $this->getConsumidorFinalJsonByVersion($version, $factura, $cliente);
        }

        Log::info('Factura construida. Items en cuerpoDocumento: ' . count($cuerpo));
        Log::info('JSON Factura completa: ' . json_encode($factura, JSON_PRETTY_PRINT));
        
        $jsonString = json_encode($factura);
        $mh_factura = factura::create([
            "cliente_id" => isset($cliente->id) ? $cliente->id : null,
            "estado" => estadoFactura::CREADA,
            "numero_control" => $numero_control,
            "codigo_generacion" => $codigo_generacion,
            "json" => $jsonString,
            "tipo_dte" => (int) $tipoDte,
            "version_dte" => $version
        ]);

        if ($this->detenerAntesDeFirmarSiEsPrueba($mh_factura, $factura)) {
            return $mh_factura;
        }

        Log::info('Iniciando enviar json custom - Tipo DTE: ' . $tipoDte);
        $jsonResponse = $this->enviarJson($factura, (int) $secuencia);
        Log::info('Finalizando enviar json custom');

        if (isset($jsonResponse['dry_run']) && $jsonResponse['dry_run']) {
            return $mh_factura;
        }
        if (isset($jsonResponse['mh_error']) && $jsonResponse['mh_error']) {
            $this->guardarRespuestaError($mh_factura, $jsonResponse);
            return $mh_factura;
        }

        if ($jsonResponse) {
            $mh_factura->estado = estadoFactura::CERTIFICADA;
            $mh_factura->respuesta_mh = json_encode($jsonResponse);
            if (isset($jsonResponse['selloRecibido'])) {
                $mh_factura->sello_recepcion = $jsonResponse['selloRecibido'];
            }
        } else {
            $mh_factura->estado = estadoFactura::RECHAZADA;
        }
        $mh_factura->save();

        // Enviar correo si fue certificada
        if ($mh_factura->estado == estadoFactura::CERTIFICADA) {
            $this->enviarCorreoFactura($mh_factura);
        }

        return $mh_factura;
    }

    public function reenviarFactura($factura_id)
    {
        $mh_factura = factura::findOrFail($factura_id);
        Log::error('reenvio json');
       
        $jsonResponse = $this->enviarJson(json_decode($mh_factura->json, true), $factura_id);
        if (isset($jsonResponse['dry_run']) && $jsonResponse['dry_run']) {
            return $mh_factura;
        }
        if (isset($jsonResponse['mh_error']) && $jsonResponse['mh_error']) {
            $this->guardarRespuestaError($mh_factura, $jsonResponse);
            return $mh_factura;
        }
        if ($jsonResponse) {
            Log::error('reenvio exitoso');
            $mh_factura->estado = estadoFactura::CERTIFICADA;
            $mh_factura->respuesta_mh = json_encode($jsonResponse);
            // Guardar sello de recepción para anulaciones futuras
            if (isset($jsonResponse['selloRecibido'])) {
                $mh_factura->sello_recepcion = $jsonResponse['selloRecibido'];
            }
        } else {
            $mh_factura->estado = estadoFactura::RECHAZADA;
        }
        $mh_factura->save();
        
        // Enviar correo si la factura fue certificada
        if ($mh_factura->estado == estadoFactura::CERTIFICADA) {
            $this->enviarCorreoFactura($mh_factura);
        }
        
        return $mh_factura;
    }

    /** JSON de invalidación por versión. */
    private function getAnulacionJsonByVersion($version, array $documento)
    {
        switch ((int) $version) {
            case 3:
                $documento['identificacion']['version'] = 3;
                $documento['identificacion']['fecEmi'] = $documento['identificacion']['fecAnula'];
                $documento['identificacion']['horEmi'] = $documento['identificacion']['horAnula'];
                $documento['identificacion']['fusion'] = null;
                unset($documento['identificacion']['fecAnula'], $documento['identificacion']['horAnula']);
                unset($documento['emisor']['tipoEstablecimiento'], $documento['emisor']['nomEstablecimiento']);
                unset($documento['documento']['montoIva']);
                return $documento;
            default:
                return $documento;
        }
    }

    public function anularFactura($factura_id, $motivo = 'Error en el monto facturado', $responsable = null, $version = null)
    {
        Log::info('Iniciando anulación de factura ID: ' . $factura_id);
        $factura = factura::findOrFail($factura_id);
        
        // Verificar que la factura esté certificada o ya enviada al cliente
        if ($factura->estado != estadoFactura::CERTIFICADA && $factura->estado != estadoFactura::CLIENTE) {
            Log::error('Intento de anular factura en estado inválido: ' . $factura->estado);
            throw new Exception('Solo se pueden anular facturas certificadas o enviadas al cliente. Estado actual: ' . $factura->estado);
        }
        
        Log::info('Factura en estado válido para anulación: ' . $factura->estado);

        // Decodificar JSON original para obtener datos necesarios
        $jsonOriginal = json_decode($factura->json);
        $tipoDte = $jsonOriginal->identificacion->tipoDte;
        $montoIva = isset($jsonOriginal->resumen->totalIva) ? $jsonOriginal->resumen->totalIva : 0;
        
        // Obtener datos del destinatario (receptor o sujetoExcluido)
        $destinatario = isset($jsonOriginal->sujetoExcluido) ? $jsonOriginal->sujetoExcluido : $jsonOriginal->receptor;
        
        // Si no se proporciona responsable, usar datos del emisor
        if (!$responsable) {
            $responsable = [
                'nombre' => $this->dte['nombre'],
                'tipoDocumento' => '36',
                'numDocumento' => str_replace('-', '', $this->dte['nit'])
            ];
        }
        
        // Generar documento de anulación
        $uuid = Uuid::uuid4()->toString();
        $now = Carbon::now();
        
        $dteAnulacion = [
            'identificacion' => [
                'version' => 2,
                'ambiente' => $this->dte['ambiente'],
                'codigoGeneracion' => strtoupper($uuid),
                'fecAnula' => $now->format('Y-m-d'),
                'horAnula' => $now->format('H:i:s')
            ],
            'emisor' => [
                'nit' => str_replace('-', '', $this->dte['nit']),
                'nombre' => $this->dte['nombre'],
                'tipoEstablecimiento' => '01',
                'nomEstablecimiento' => $this->dte['nombre_comercial'],
                'codEstableMH' => 'M001',
                'codEstable' => 'M001',
                'codPuntoVentaMH' => 'P001',
                'codPuntoVenta' => 'P001',
                'telefono' => $this->dte['telefono'],
                'correo' => $this->dte['correo']
            ],
            'documento' => [
                'tipoDte' => $tipoDte,
                'codigoGeneracion' => $factura->codigo_generacion,
                'selloRecibido' => $factura->sello_recepcion,
                'numeroControl' => $factura->numero_control,
                'fecEmi' => $factura->created_at->format('Y-m-d'),
                'montoIva' => round($montoIva, 2),
                'codigoGeneracionR' => null,
                'tipoDocumento' => isset($destinatario->tipoDocumento) ? $destinatario->tipoDocumento : null,
                'numDocumento' => isset($destinatario->numDocumento) ? $destinatario->numDocumento : null,
                'nombre' => isset($destinatario->nombre) ? $destinatario->nombre : null,
                'telefono' => isset($destinatario->telefono) ? $destinatario->telefono : null,
                'correo' => isset($destinatario->correo) ? $destinatario->correo : null
            ],
            'motivo' => [
                'tipoAnulacion' => 2,
                'motivoAnulacion' => substr($motivo, 0, 250),
                'nombreResponsable' => $responsable['nombre'],
                'tipDocResponsable' => $responsable['tipoDocumento'],
                'numDocResponsable' => str_replace('-', '', $responsable['numDocumento']),
                'nombreSolicita' => $responsable['nombre'],
                'tipDocSolicita' => $responsable['tipoDocumento'],
                'numDocSolicita' => str_replace('-', '', $responsable['numDocumento'])
            ]
        ];

        $version = $version !== null ? (int) $version : (int) $this->dte['version_anulacion'];
        $dteAnulacion = $this->getAnulacionJsonByVersion($version, $dteAnulacion);

        // Guardar JSON de anulación para debug
        $jsonString = json_encode($dteAnulacion, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rutaJson = storage_path('signed_dtes/anulacion-' . $now->format('YmdHis') . '.json');
        file_put_contents($rutaJson, $jsonString);
        Log::info('JSON de anulación guardado en: ' . $rutaJson);

        if ($this->esModoPrueba()) {
            Log::info('MH_DRY_RUN activo: anulación generada sin firmar ni enviar.', ['factura_id' => $factura->id, 'ruta' => $rutaJson]);
            return false;
        }

        // Firmar documento de anulación
        Log::info('Firmando documento de anulación');
        $jwt = $this->firmarJson($rutaJson);
        Log::info('Documento de anulación firmado');

        // Crear wrapper para envío al MH
        $wrapper = [
            'ambiente' => $this->dte['ambiente'],
            'idEnvio' => 1,
            'version' => $version,
            'documento' => $jwt
        ];

        // Enviar anulación al MH
        Log::info('Obteniendo token de autenticación');
        $token = $this->auth();
        $client = new \GuzzleHttp\Client();
        Log::info('Enviando anulación al MH. URL: ' . $this->dte['url_anulacion']);
        
        try {
            // Enviar a endpoint de anulación
            $response = $client->post($this->dte['url_anulacion'], [
                'headers' => [
                    'Authorization' => $token,
                    'Content-Type' => 'application/json'
                ],
                'json' => $wrapper
            ]);

            $result = json_decode($response->getBody(), true);
            Log::info('Respuesta de anulación DTE: ' . json_encode($result));

            if (isset($result['estado']) && $result['estado'] === 'PROCESADO') {
                $factura->estado = estadoFactura::ANULADA;
                $factura->respuesta_anulacion = json_encode($result);
                $factura->version_anulacion = $version;
                $factura->save();
                Log::info('Factura anulada exitosamente. ID: ' . $factura->id);
                return true;
            } else {
                $estado = isset($result['estado']) ? $result['estado'] : 'sin estado';
                Log::warning('Anulación no procesada. Estado: ' . $estado);
            }

            return false;
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            $responseBody = $e->getResponse() ? (string) $e->getResponse()->getBody() : 'No response body';
            Log::error('Error al anular DTE: ' . $e->getMessage());
            Log::error('Respuesta completa del MH: ' . $responseBody);
            Log::error('DTE Anulación enviado: ' . json_encode($dteAnulacion));
            return false;
        } catch (\Exception $e) {
            Log::error('Error al anular DTE: ' . $e->getMessage());
            return false;
        }
    }

    public function contingencia($ids, $motivo,$fInicio,$fFin,$hInicio,$hFin, $version = null)
    {
        Log::info('Iniciando proceso de contingencia para facturas: ' . implode(', ', $ids));
    {
        $detalleDTE = [];
        $now = Carbon::now();
        $i=1;
        foreach ($ids as $id) {
            $factura = factura::findOrFail($id);
            $tipoDteStr = str_pad($factura->tipo_dte, 2, '0', STR_PAD_LEFT);
            $detalleDTE[] = [
                "tipoDoc" => $tipoDteStr,
                "codigoGeneracion" => $factura->codigo_generacion,
                "noItem" => $i
            ];
            Log::info('Agregando factura a contingencia. ID: ' . $factura->id);
            $i++;
        }
        $identificacion = [
            'version' => 3,
            'ambiente' => $this->dte['ambiente'],
            'codigoGeneracion' => strtoupper(Uuid::uuid4()->toString()),
            'fTransmision' => $now->format('Y-m-d'),
            'hTransmision' => $now->format('H:i:s')
        ];
         $emisor = [
            'nit' => $this->dte['nit'],
            'nombre' => $this->dte['nombre'],
            "nombreResponsable" => $this->dte['nombreResponsable'],
            "tipoDocResponsable" => "13",
            "numeroDocResponsable" => $this->dte['duiResponsable'],
            "tipoEstablecimiento" => "01",
            "codEstableMH" => null,
            "codPuntoVenta" => null,
            "telefono"=> $this->dte['telefono'],
            "correo"=> $this->dte['correo']
        ];
         $motivoDte = [
            "fInicio" => $fInicio ,
            "fFin" => $fFin,
            "hInicio" => $hInicio,
            "hFin" => $hFin,
            "tipoContingencia" => 1,
            "motivoContingencia" => $motivo
        ];
        $dteContingencia = [
            'identificacion' => $identificacion,
            'emisor' => $emisor,
            'motivo' => $motivoDte,
            'detalleDTE' => $detalleDTE
        ];
        $version = $version !== null ? (int) $version : (int) $this->dte['version_contingencia'];
        $dteContingencia = $this->getContingenciaJsonByVersion($version, $dteContingencia);
        $jsonString = json_encode($dteContingencia, JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES);
        $rutaJson = storage_path('signed_dtes/contingencia-' . $now->format('YmdHis') . '.json');
        file_put_contents($rutaJson, $jsonString);
        Log::info('JSON de contingencia guardado en: ' . $rutaJson);

        if ($this->esModoPrueba()) {
            Log::info('MH_DRY_RUN activo: contingencia generada sin firmar ni enviar.', ['ruta' => $rutaJson]);
            return true;
        }

        // Firmar documento de contingencia
        Log::info('Firmando documento de contingencia');
        $jwt = $this->firmarJson($rutaJson);
        Log::info('Documento de contingencia firmado');

        // Crear wrapper para envío al MH
        $wrapper = [
            'ambiente' => $this->dte['ambiente'],
            'idEnvio' => 1,
            'version' => $version,
            'documento' => $jwt
        ];

        // Enviar contingencia al MH
        Log::info('Obteniendo token de autenticación');
        $token = $this->auth();
        $client = new \GuzzleHttp\Client();
        Log::info('Enviando contingencia al MH. URL: ' . $this->dte['url_contingencia']);
        
        try {
            // Enviar a endpoint de contingencia
            $response = $client->post($this->dte['url_contingencia'], [
                'headers' => [
                    'Authorization' => $token,
                    'Content-Type' => 'application/json'
                ],
                'json' => $wrapper
            ]);

            $result = json_decode($response->getBody(), true);
            Log::info('Respuesta de contingencia DTE: ' . json_encode($result));
            Log::info('Iniciando envio de facturas');
            if($result['estado'] == 'RECHAZADO'){
                Log::error('Contingencia no procesada. Estado: ' . $result['estado']);
                return false;
            }
            foreach ($ids as $id) {
                $factura = factura::findOrFail($id);
                $this->reenviarFactura($factura->id);
            }
           
        } catch (\GuzzleHttp\Exception\ClientException $e) {
            $responseBody = $e->getResponse() ? (string) $e->getResponse()->getBody() : 'No response body';
            Log::error('Error al enviar contingencia DTE: ' . $e->getMessage());
            Log::error('Respuesta completa del MH: ' . $responseBody);
            Log::error('DTE Contingencia enviado: ' . json_encode($dteContingencia));
            return false;
        } catch (\Exception $e) {
            Log::error('Error al enviar contingencia DTE: ' . $e->getMessage());
            return false;
        }
    }     
        Log::info('Contingencia procesada exitosamente para todas las facturas.');
        return true;
    }    
}
