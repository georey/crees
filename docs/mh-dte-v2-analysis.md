# Análisis de actualización de DTE de Hacienda

Fecha de revisión: 2026-11-23.

## Esquemas entregados y versión que debe configurarse

| Documento | Archivo revisado | Tipo DTE | Versión del esquema |
| --- | --- | --- | --- |
| Factura de consumidor final | `storage/mh/v2/v2/fe-f-v2.json` | `01` | `2` |
| Comprobante de crédito fiscal | `storage/mh/v2/v4/fe-ccf-v4.json` | `03` | `4` |
| Factura de sujeto excluido | `storage/mh/v2/v2/fe-fse-v2.json` | `14` | `2` |
| Evento de invalidación | `storage/mh/v2/v3/invalidacion-schema-v3.json` | Evento | `3` |

Los archivos son JSON Schema Draft 7, sus títulos y constantes `identificacion.version` y `tipoDte` coinciden con los cuatro documentos objetivo. Los archivos en disco llevan fecha de modificación entre el 27 y 30 de julio de 2026. El paquete no contiene manifiesto firmado ni URL de origen, por lo que esa fecha no permite autenticar por sí sola la publicación de agosto; sí permite confirmar la coherencia técnica del conjunto descargado.

Valores previstos para el entorno:

```dotenv
MH_VERSION_CONSUMIDOR_FINAL=2
MH_VERSION_CREDITO_FISCAL=4
MH_VERSION_SUJETO_EXCLUIDO=2
MH_VERSION_ANULACION=3
```

## Información disponible actualmente

La tabla/modelo `clientes` ya proporciona identificación nacional (`dui`, y en las pantallas también `nit`), `nrc`, nombre y apellido, dirección, departamento, municipio, teléfono y correo. Los catálogos `mh_departamentos`, `mh_municipios` y `mh_actividad_economica` ya existen. Se agregó `mh_distritos` y `clientes.distrito_id`.

`pagos` ya conserva monto, fecha y la relación con el préstamo. `mh_factura` ya conserva el JSON original, tipo DTE, número de control, código de generación, sello de recepción y respuestas de Hacienda. Con el JSON original y el sello se pueden construir los datos del documento a invalidar; no se requiere duplicarlos en otra tabla.

## Campos faltantes y tratamiento propuesto

| Ámbito | Campo | Estado | Tratamiento |
| --- | --- | --- | --- |
| Cliente/receptor | Tipo de documento MH | Falta | Agregar `clientes.tipo_documento`. No se debe inferir siempre: DUI/NIT existentes cubren la mayoría, pero pasaporte u otro documento requieren la selección explícita. |
| Cliente/receptor | Número de documento para DTE | Parcial | `dui`/`nit` cubren registros actuales; agregar `clientes.num_documento` permite conservar el documento elegido y soportar los tipos admitidos por MH. |
| Receptor de CCF manual | Actividad económica | Ya se captura | Se conserva únicamente dentro de `mh_factura.json`. No se agregará columna a `clientes`, pues el CCF se emite excepcionalmente y la pantalla actual ya solicita el dato. |
| Dirección de emisor y receptor | Distrito | Falta | Los esquemas 01 v2, 03 v4 y 14 v2 lo requieren dentro de `direccion`. Agregar `mh_distritos`, `clientes.distrito_id` y la configuración `MH_DISTRITO` para el emisor. |
| Cliente/receptor | Nombre comercial | No persistido | Para CCF es una propiedad requerida del JSON pero puede enviarse `null`. No requiere columna mientras no se quiera capturar un nombre comercial del receptor. |
| Pago | Condición de operación | Falta | Agregar `pagos.condicion_operacion` (`1` contado, `2` crédito, `3` otro) para no seguir fijando contado. |
| Pago | Forma, referencia y plazo | Falta | Agregar código, referencia, plazo y período de pago. El actual servicio fija efectivo (`01`) y no guarda referencia/plazo. |
| Factura emitida | Versión aplicada | Falta | Agregar `mh_factura.version_dte`, necesario para trazabilidad y para no interpretar documentos históricos con un esquema nuevo. |
| Invalidación | Tipo/motivo y solicitante | Parcial | El DTE original aporta documento, receptor y sello; la configuración aporta responsable. La UI actual no captura tipo/motivo ni solicitante. Deben solicitarse al anular y quedar dentro del JSON/`respuesta_anulacion`; no se exige una nueva columna. |

## Diferencias funcionales detectadas que afectan la siguiente fase

- Los tres esquemas requieren `direccion.departamento`, `direccion.municipio`, `direccion.distrito` y `direccion.complemento`, para emisor y receptor. El proyecto sólo implementa los primeros dos y complemento.
- El esquema FSE v2 requiere el bloque `receptor`; el código actual construye `sujetoExcluido`, que no corresponde al archivo revisado.
- La invalidación v3 requiere `identificacion.fecEmi`, `horEmi` y `fusion`; el código actual produce versión 2 y usa `fecAnula`/`horAnula`.
- CCF pasa de la versión usada actualmente (`3`) a `4`.
- Los datos de pago se encuentran codificados como contado/efectivo. Deben provenir de la captura al registrar el pago o al emitir una factura manual.

## Puntos de captura que se modificarán después de aprobar la base de datos

1. `resources/views/principal/cliente/fields.blade.php`, `clienteController` y el modelo `cliente`: identificación MH y distrito de clientes persistentes.
2. `resources/views/principal/pago/create.blade.php`, `pagoController` y el modelo `pago`: condición y forma de pago, referencia, plazo y período.
3. `resources/views/hacienda/index.blade.php` y `mhController`: los mismos datos para emisión manual, más validación específica para CCF/FSE.
4. `resources/views/hacienda/permissions.blade.php`, `mhController::anularFactura` y los flujos de reversión de pago: tipo y motivo de invalidación, y datos del solicitante cuando correspondan.
5. `app/Services/mhService.php`: se abordará únicamente después de confirmar los cambios de base de datos. Se conservarán las funciones públicas existentes y se agregará la selección por versión solicitada.

## Catálogos

| Catálogo | Estado | Acción |
| --- | --- | --- |
| Departamentos MH | Existe | Conservar y verificar que coincida con el catálogo actualizado de Hacienda. |
| Municipios MH | Existe | Conservar y verificar que coincida con el catálogo actualizado de Hacienda. |
| Distritos MH | Cargado | `mh_distritos` contiene los 263 registros de `storage/mh/cat/distritos.json`; la unicidad se controla por departamento, municipio y distrito. |
| Actividades económicas | Existe | Conservar y actualizar únicamente si Hacienda publicó una nueva versión. |
| Tipos de documento | Falta como catálogo interno | Recomendado para poblar y validar `clientes.tipo_documento`; no bloqueará la estructura si inicialmente se controla en código. |
| Condiciones y formas de pago; períodos de plazo | Faltan como catálogos internos | Recomendado para las listas de la UI y validación. Los esquemas describen los campos, pero el paquete descargado no incluye los valores de catálogo. |
| Tipos de invalidación | Falta como catálogo interno | Recomendado para la pantalla de anulación; el esquema exige el código, pero no enumera sus valores. |
| Unidades de medida, tipos de ítem y tributos | No se administran como catálogos MH | Recomendados si se emitirán facturas manuales con variedad de productos/servicios; para los pagos de préstamo actuales puede mantenerse la configuración controlada. |

Los JSON Schema descargados no incluyen archivos de datos para esos catálogos. Antes de cargar valores nuevos se deben obtener del paquete oficial de catálogos de Hacienda, no inventarlos.

## Comparación a nivel de código (`mhService`)

La siguiente revisión compara los campos obligatorios de los cuatro JSON Schema con las estructuras que el código construye en `generarFactura`, `generarFacturaCustom` y `anularFactura`. No se realizaron cambios de comportamiento durante esta revisión.

| Bloque | Estado en el código actual | Ajuste requerido para los esquemas descargados |
| --- | --- | --- |
| Versión DTE | `generarFacturaCustom` fija CCF en `3`; los demás tipos toman `MH_VERSION`. | Seleccionar por tipo con las cuatro variables de entorno: 01=`2`, 03=`4`, 14=`2`, anulación=`3`. Persistir la versión usada en `mh_factura`. |
| Identificación 01/03/14 | Los 12 campos requeridos existen. | Cambiar sólo la selección de versión. |
| Dirección del emisor | Construye departamento, municipio y complemento. | Agregar `distrito`, obligatorio en los tres esquemas, alimentado por `MH_DISTRITO`. |
| Dirección del receptor | Construye departamento, municipio y complemento. | Agregar `distrito`, alimentado desde el cliente o la captura manual. |
| Emisor 01/03/14 | Incluye los campos requeridos, pero además envía `tipoEstablecimiento`, `codEstableMH` y `codPuntoVentaMH`. | Los esquemas nuevos tienen `additionalProperties: false` en `emisor`; enviar sólo `nit`, `nrc`, `nombre`, `nombreComercial` cuando aplique, actividad, dirección, teléfono, correo, `codEstable` y `codPuntoVenta`. |
| Receptor 01 | La emisión automática usa DUI como número, pero fija `tipoDocumento` en `36`. | Obtener tipo y número desde el cliente. No se debe combinar DUI con el código de NIT. |
| Receptor 03 | Están presentes NIT, NRC, nombre, actividad, dirección, teléfono y correo. | Agregar distrito. `nombreComercial` puede permanecer explícitamente en `null`. Eliminar los valores por defecto ficticios de actividad (`71102` y su descripción). |
| Receptor 14 | Construye la información requerida, pero basada únicamente en `nit` y deducción por longitud. | Capturar tipo y número de documento explícitamente, agregar distrito y usar el bloque raíz `receptor`. |
| Raíz de FSE 14 | El código genera `sujetoExcluido`. | El esquema FSE v2 requiere `receptor`; `sujetoExcluido` no es una propiedad admitida. |
| Raíz de 01/03 | Se agrega `extension`. | Los esquemas 01 v2 y 03 v4 tienen `additionalProperties: false` y no declaran `extension`; debe quitarse en las versiones nuevas. |
| Ítems 01 | Incluye todos los campos obligatorios del ítem. | Validar códigos contra catálogos. La cantidad no debe truncarse a entero si se permitirán fracciones. |
| Ítems 03 | Incluye todos los campos obligatorios, pero fuerza `uniMedida` a `99`. | Usar la unidad capturada y validar tipo de ítem, unidad, tributos y código de producto/servicio según el catálogo. |
| Ítems 14 | Incluye todos los campos obligatorios. | Validar tipo de ítem y unidad con catálogo; no requiere columna adicional si los ítems siguen siendo transitorios de la factura manual. |
| Resumen 01 | Envía `ivaRete1` y no envía `ivaRete` ni `observaciones`. | Renombrar a `ivaRete` y agregar `observaciones` (puede ser `null`). |
| Resumen 03 | Envía `ivaPerci1` e `ivaRete1`; faltan `ivaPerci`, `ivaRete` y `observaciones`. | Usar exactamente los nombres v4: `ivaPerci`, `ivaRete`, `observaciones`. |
| Resumen 14 | Incluye todos los campos requeridos; agrega `ivaRete1`, que no forma parte del esquema. | Eliminar ese campo para el generador v2 y cargar condición/pagos desde los datos de pago, no fijarlos. |
| Forma de pago | En los tres tipos se fija contado y efectivo (`condicionOperacion=1`, código `01`). | Usar las columnas propuestas de `pagos`: condición, código, referencia, plazo y período. El esquema define `plazo` como texto y `periodo` como número. |
| Anulación: identificación | Genera versión `2`, `fecAnula` y `horAnula`. | Para v3 enviar versión configurada, `fecEmi`, `horEmi` y `fusion`. |
| Anulación: emisor | Incluye `tipoEstablecimiento` y `nomEstablecimiento`. | En v3 no son propiedades admitidas; conservar únicamente los ocho campos definidos por el esquema. |
| Anulación: documento | Incluye todos los requeridos, pero también `montoIva`. | Eliminar `montoIva` para v3. La extracción debe priorizar `receptor` y conservar compatibilidad de lectura con los JSON históricos que tengan `sujetoExcluido`. |
| Anulación: motivo | Tiene todos los campos requeridos, pero `tipoAnulacion` se fija en `2` y solicitante/responsable se toman siempre del emisor. | Capturar tipo, motivo y solicitante; permitir responsable separado cuando aplique. |
| Wrapper de anulación | Fija `version=2`. | Tomar `MH_VERSION_ANULACION` (`3`). |

### Datos que aún deben entrar al código

Además de las columnas del SQL, las siguientes configuraciones/capturas son necesarias para producir documentos válidos:

- Configuración del emisor: `MH_DISTRITO`, `MH_COD_ESTABLE`, `MH_COD_PUNTO_VENTA` y, para anulación, los códigos MH equivalentes si Hacienda los exige para el emisor autorizado. Hoy están codificados como `M001`/`P001`.
- Cliente: tipo/número de documento y distrito; para CCF manual, la actividad económica se mantiene como dato de la factura y no del cliente.
- Factura manual: distrito, tipo/número de documento y observaciones; condición/forma de pago, referencia, plazo y período.
- Invalidación: tipo de invalidación, motivo, datos del solicitante y, cuando no sea el emisor, datos del responsable.

Estas diferencias de código no requieren nuevas tablas adicionales a las ya propuestas, salvo los catálogos que se decida administrar para validar y presentar listas de selección.

## Catálogos geográficos cargados

Se actualizaron los 15 departamentos y los 44 municipios usando los JSON de `storage/mh/cat`. Los IDs existentes se conservaron, por lo que las relaciones actuales de `clientes.departamento_id` y `clientes.municipio_id` no cambiaron; únicamente se corrigieron los códigos MH y nombres. Se cargaron los 263 distritos tal como vienen en el catálogo, identificados por `(departamento_codigo, municipio_codigo, codigo)`; no se guarda una clave concatenada.

Los clientes preexistentes conservan `distrito_id = NULL`: no se infiere el distrito. La captura de pagos muestra esa falta y bloquea el envío tanto en el navegador como en el servidor hasta que se complete el cliente.

## Implementación de versiones en `mhService`

Las funciones públicas conservan compatibilidad mediante un parámetro final opcional de versión. Sin parámetro, seleccionan la versión desde `MH_VERSION_CONSUMIDOR_FINAL`, `MH_VERSION_CREDITO_FISCAL`, `MH_VERSION_SUJETO_EXCLUIDO` o `MH_VERSION_ANULACION`. La selección por tipo está aislada en `getConsumidorFinalJsonByVersion`, `getCreditoFiscalJsonByVersion`, `getSujetoExcluidoJsonByVersion` y `getAnulacionJsonByVersion`.

Para las versiones vigentes se agrega distrito a las direcciones, se envían únicamente las propiedades permitidas del emisor, se renombraron los campos de retención/percepción requeridos por los esquemas nuevos y FSE v2 usa `receptor`. La versión usada se conserva en `mh_factura.version_dte` y, al invalidar, en `mh_factura.version_anulacion`. El wrapper de envío toma la versión incluida en el JSON firmado.

`MH_DRY_RUN=true` permite revisar una emisión sin firmarla, transmitirla ni enviar correo. El documento permanece en estado `CREADA`, se almacena en `mh_factura.json` y se deja una copia legible en `storage/logs/json/preview-<id>-<fecha>.json`. Debe volver a `false` antes de operar normalmente.

## Alcance pendiente de aprobación

El archivo SQL propuesto para MariaDB 10.1 está en `database/sql/2026_11_23_mh_dte_v2_mariadb.sql`. No se ha ejecutado ni se han modificado migraciones, modelos, controladores, vistas o el servicio de Hacienda.
