@extends('layouts.master')
@section('title')
Facturacion Electronica
@stop
@section('titleBreadcrumb')
Facturacion Electronica
@stop
@section('content')
	<div class="box-body">
		<div class="box">
			<div class="box-body">
				<form id="hacienda_factura_form" class="form-horizontal" role="form" method="POST" action="{{ url('/hacienda/generar_factura') }}">
					<input type="hidden" name="_token" value="{{ csrf_token() }}">
					<div class="form-group col-md-12">
						<label for="tipo_dte">Tipo de Documento</label>
						<select style="width: 100%;" id="tipo_dte" name="tipo_dte" required class="form-control select2">
							<option value="01" selected>Factura (Consumidor Final)</option>
							<option value="03">Crédito Fiscal (Contribuyente)</option>
							<option value="14">Sujeto Excluido</option>
						</select>
					</div>

					<!-- Campos para Factura Consumidor Final (01) -->
					<div id="cliente_fields" class="form-group col-md-12">
						<label for="cliente_id">Cliente</label>
						<select style="width: 100%;" id="cliente_id" name="cliente_id"
							class="form-control select2 validation_required">
							<option>-- Seleccione una opcion --</option>
							@foreach($prestamos as $prestamo)
								<option value="{{ $prestamo->cliente->id }}">
									{{$prestamo->codigo . " - " . $prestamo->nombre_completo}}
								</option>
							@endforeach
						</select>
						<div id="missing-data" class="hidden alert alert-error"></div>
					</div>

					<!-- Campos para Crédito Fiscal (03) y Sujeto Excluido (14) -->
					<div id="receptor_manual" style="display: none;">
						<!-- Checkbox Retiene Renta para Sujeto Excluido -->
						<div class="form-group col-md-12" id="retiene_renta_field" style="display:none;">
							<div class="checkbox">
								<label>
									<input type="checkbox" id="retiene_renta" name="retiene_renta" checked>
									Retiene renta
								</label>
							</div>
								<div class="radio" id="domiciliado_group" style="display:none;">
								<label>
										<input type="radio" id="domiciliado" name="domiciliado" value="domiciliado" checked disabled>
										Domiciliado
									</label>
									<label>
										<input type="radio" id="extranjero" name="domiciliado" value="extranjero" disabled>
									Extranjero
								</label>
							</div>
						</div>
						<div class="form-group col-md-3">
							<label for="nombre">Nombre</label>
							<input type="text" class="form-control" id="nombre" name="nombre">
						</div>

						<div class="form-group col-md-3">
							<label for="apellido">Apellido</label>
							<input type="text" class="form-control" id="apellido" name="apellido">
						</div>

						<div class="form-group col-md-3">
							<label for="nit">NIT</label>
							<input type="text" class="form-control" id="nit" name="nit" placeholder="0614-000000-000-0">
						</div>
						<div class="form-group col-md-3" id="tipo_documento_field">
							<label for="tipo_documento" style="display: block;">Tipo de documento</label>
							<select style="width: 100%;" id="tipo_documento" name="tipo_documento" class="form-control select2">
								<option value="">-- Seleccione --</option>
								<option value="13">DUI</option>
								<option value="36">NIT</option>
							</select>
						</div>
						<div class="form-group col-md-3" id="num_documento_field">
							<label for="num_documento">Número de documento</label>
							<input type="text" class="form-control" id="num_documento" name="num_documento" maxlength="20">
						</div>

<div class="form-group col-md-3" id="nrc_field">
							<label for="nrc">NRC</label>
							<input type="text" class="form-control" id="nrc" name="nrc" placeholder="000000-0">
						</div>

						<div class="form-group col-md-6">
							<label for="correo">Correo Electrónico</label>
							<input type="email" class="form-control" id="correo" name="correo">
						</div>

						<div class="form-group col-md-6" id="telefono_field">
							<label for="telefono">Teléfono</label>
							<input type="text" class="form-control" id="telefono" name="telefono" maxlength="9" placeholder="9999-9999" data-inputmask='"mask": "9999-9999"' data-mask>
						</div>
					<div class="form-group col-md-4">
						<label for="departamento">Departamento</label>
						<select style="width: 100%;" id="departamento" name="departamento" class="form-control select2">
							<option value="">-- Seleccione departamento --</option>
							@foreach($departamentos as $depto)
								<option value="{{ $depto->codigo }}" data-codigo="{{ $depto->codigo }}">{{ $depto->nombre }}</option>
							@endforeach
						</select>
					</div>

					<div class="form-group col-md-4">
						<label for="municipio">Municipio</label>
						<select style="width: 100%;" id="municipio" name="municipio" class="form-control select2">
							<option value="">-- Seleccione municipio --</option>
							@foreach($municipios as $muni)
								<option value="{{ $muni->codigo }}" data-departamento="{{ $muni->departamento_codigo }}">{{ $muni->nombre }}</option>
							@endforeach
						</select>
					</div>
					<div class="form-group col-md-4">
						<label for="distrito">Distrito</label>
						<select style="width: 100%;" id="distrito" name="distrito" class="form-control select2">
							<option value="">-- Seleccione distrito --</option>
							@foreach($distritos as $distrito)
								<option value="{{ $distrito->codigo }}" data-departamento="{{ $distrito->departamento_codigo }}" data-municipio="{{ $distrito->municipio_codigo }}">{{ $distrito->nombre }}</option>
							@endforeach
						</select>
					</div>

					<div class="form-group col-md-4">
						<label for="complemento">Dirección</label>
						<input type="text" class="form-control" id="complemento" name="complemento" placeholder="Dirección completa">
					</div>
					<div class="form-group col-md-12" id="actividad_economica_field">
						<label for="actividad_economica">Actividad Económica</label>
						<select style="width: 100%;" id="actividad_economica" name="actividad_economica" class="form-control select2">
							<option value="">-- Seleccione una actividad económica --</option>
							@foreach($actividades_economicas as $actividad)
								<option value="{{ $actividad->codigo }}">{{ $actividad->codigo }} - {{ $actividad->descripcion }}</option>
							@endforeach
						</select>
					</div>
					<div class="form-group col-md-4">
						<label for="condicion_operacion" style="display: block;">Condición de operación</label>
						<select style="width: 100%;" id="condicion_operacion" name="condicion_operacion" class="form-control select2">
							<option value="1" selected>Contado</option>
							<option value="2">Crédito</option>
							<option value="3">Otro</option>
						</select>
					</div>
					<div class="form-group col-md-4">
						<label for="codigo_forma_pago" style="display: block;">Forma de pago</label>
						<select style="width: 100%;" id="codigo_forma_pago" name="codigo_forma_pago" class="form-control select2">
							<option value="01" selected>01 - Billetes y monedas</option>
							<option value="02">02 - Tarjeta Débito</option>
							<option value="03">03 - Tarjeta Crédito</option>
							<option value="04">04 - Cheque</option>
							<option value="05">05 - Transferencia-Depósito Bancario</option>
							<option value="08">08 - Dinero electrónico</option>
							<option value="09">09 - Monedero electrónico</option>
							<option value="11">11 - Bitcoin</option>
							<option value="12">12 - Otras Criptomonedas</option>
							<option value="13">13 - Cuentas por pagar del receptor</option>
							<option value="14">14 - Giro bancario</option>
							<option value="99">99 - Otros (se debe indicar el medio de pago)</option>
						</select>
					</div>
					<div class="form-group col-md-4">
						<label for="referencia_pago">Referencia de pago</label>
						<input type="text" class="form-control" id="referencia_pago" name="referencia_pago" maxlength="100">
					</div>
					<div class="form-group col-md-6">
						<label for="plazo_pago" style="display: block;">Plazo de pago</label>
						<select style="width: 100%;" id="plazo_pago" name="plazo_pago" class="form-control select2">
							<option value="">-- No aplica --</option>
							<option value="01">01 - Días</option>
							<option value="02">02 - Meses</option>
							<option value="03">03 - Años</option>
						</select>
					</div>
					<div class="form-group col-md-6">
						<label for="periodo_pago">Período de plazo</label>
						<input type="number" min="1" class="form-control" id="periodo_pago" name="periodo_pago">
					</div>
					<div class="form-group col-md-12">
						<label for="observaciones">Observaciones</label>
						<input type="text" class="form-control" id="observaciones" name="observaciones" maxlength="300">
					</div>
					<div class="form-group col-md-12" id="actividad_economica_field">
								<label for="tipo">Tipo</label>
							<select style="width: 100%;" id="tipo" name="tipo[]" class="form-control select2 validation_required">
								<option value="1">Bien</option>
								<option value="2" selected>Servicio</option>
								<option value="3">Bien y servicio</option>
							</select>
							</div>
						</div>
						@for ($i = 0; $i < 5; $i++)
						<div class="form-row col-md-12">
						<div class="form-group col-md-1">
							<label for="unidad_medida">Unidad</label>
							<select style="width: 100%;" id="unidad_medida" name="unidad_medida[]" class="form-control select2 validation_required">
									<option value="99">Otra</option>
									<option value="59">Unidad</option>
								</select>
							</div>
							<div class="form-group col-md-3">
								<label for="descripcion">Descripcion</label>
								<input type="text" class="form-control" name="descripcion[]">
							</div>
							<div class="form-group col-md-2">
								<label for="cantidad">Cantidad</label>
								<input type="text" class="form-control" name="cantidad[]">
							</div>
							
							<div class="form-group col-md-2">
								<label for="precio_unitario">Precio U</label>
								<input type="text" class="form-control" name="precio_unitario[]">
							</div>
							<div class="form-group col-md-1">
								<label for="descuento">Descuento</label>
								<input type="text" class="form-control" name="descuento[]">							
							</div>
							<div class="form-group col-md-1">
								<label for="no_suj">No Suj</label>
								<input type="text" class="form-control" name="no_suj[]">										
							</div>
							<div class="form-group col-md-1">
								<label for="exenta">Exenta</label>
								<input type="text" class="form-control" name="exenta[]">		
							</div>
					
</div>
						@endfor
					</div>
 <div id="items-container"></div>
					<button type="submit">Generar</button>
				</form>
			</div>
				</div>
			</div>
@endsection
@section('scripts')
	
	<script type="text/javascript">
		$(document).ready(function() {
			var opcionesMunicipios = $('#municipio option[data-departamento]').clone();
			var opcionesDistritos = $('#distrito option[data-municipio]').clone();

			function filtrarMunicipios() {
				var departamento = $('#departamento').val();
				var municipio = $('#municipio');

				municipio.empty().append('<option value="">-- Seleccione municipio --</option>');
				if (departamento) {
					opcionesMunicipios.each(function() {
						if ($(this).attr('data-departamento') === departamento) {
							municipio.append($(this).clone());
						}
					});
				}

				municipio.prop('disabled', !departamento);
				municipio.trigger('change.select2');
				filtrarDistritos();
			}

			function filtrarDistritos() {
				var departamento = $('#departamento').val();
				var municipio = $('#municipio').val();
				var distrito = $('#distrito');

				distrito.empty().append('<option value="">-- Seleccione distrito --</option>');
				if (departamento && municipio) {
					opcionesDistritos.each(function() {
						if ($(this).attr('data-departamento') === departamento && $(this).attr('data-municipio') === municipio) {
							distrito.append($(this).clone());
						}
					});
				}

				distrito.prop('disabled', !(departamento && municipio));
				distrito.trigger('change.select2');
			}
			function toggleRetieneRentaRadios() {
				var esSujetoExcluido = $('#tipo_dte').val() == '14';
				var activo = $('#retiene_renta').is(':checked');
				var radios = $('input[name="domiciliado"]');
				radios.prop('disabled', !(esSujetoExcluido && activo));
				$('#domiciliado_group').toggle(esSujetoExcluido && activo);
			}

			// Función para mostrar/ocultar campos según tipo de documento
			function toggleReceptorFields() {
				var tipoDte = $('#tipo_dte').val();
				if (tipoDte == '01') {
					// Factura consumidor final - mostrar select de cliente
					$('#cliente_fields').show();
					$('#receptor_manual').hide();				$('#nrc_field').show();					$('#actividad_economica_field').hide();
					$('#cliente_id').prop('required', true);
					$('#nombre, #apellido').prop('required', false);
					$('#actividad_economica').prop('required', false);
					$('#tipo_documento, #num_documento, #distrito').prop('required', false);
				} else if (tipoDte == '03') {
					// Crédito fiscal - mostrar campos manuales, NRC y actividad económica
					$('#cliente_fields').hide();
					$('#receptor_manual').show();
					$('#nrc_field').show();
					$('#actividad_economica_field').show();
					$('#cliente_id').prop('required', false);
					$('#nombre, #apellido, #actividad_economica, #distrito').prop('required', true);
					$('#tipo_documento, #num_documento').prop('required', false);
				} else if (tipoDte == '14') {
					// Sujeto excluido - mostrar campos manuales y actividad económica, ocultar NRC
					$('#cliente_fields').hide();
					$('#receptor_manual').show();
					$('#nrc_field').hide();
					$('#actividad_economica_field').show();
					$('#cliente_id').prop('required', false);
					$('#nombre, #apellido, #tipo_documento, #num_documento, #distrito').prop('required', true);
					$('#actividad_economica').prop('required', false);
					$('#retiene_renta_field').show();
				} else {
					// Otros tipos - mostrar campos manuales sin actividad económica
					$('#cliente_fields').hide();
					$('#receptor_manual').show();
					$('#actividad_economica_field').hide();
					$('#cliente_id').prop('required', false);
					$('#nombre, #apellido').prop('required', true);
					$('#actividad_economica').prop('required', false);
				}
				if (tipoDte == '14') {
					$('#retiene_renta_field').show();
				} else {
					$('#retiene_renta_field').hide();
					$('#domiciliado_group').hide();
				}
				toggleRetieneRentaRadios();
			}

			// Ejecutar al cargar la página
			toggleReceptorFields();
			$('#retiene_renta').on('change', toggleRetieneRentaRadios);
			$('#municipio').on('change', filtrarDistritos);
			$('#departamento').on('change', filtrarMunicipios);
			filtrarMunicipios();

			$('#hacienda_factura_form').on('submit', function(event) {
				var tipoDte = $('#tipo_dte').val();
				var telefono = $('#telefono').val();
				var digitosTelefono = telefono.replace(/\D/g, '');
				var esFacturaManual = tipoDte === '03' || tipoDte === '14';

				$('#telefono_field').removeClass('has-error');
				if (esFacturaManual && digitosTelefono.length > 0 && digitosTelefono.length !== 8) {
					event.preventDefault();
					$('#telefono_field').addClass('has-error');
					alert('El teléfono debe contener los 8 dígitos, con formato 9999-9999.');
					$('#telefono').focus();
				}
			});

			// Ejecutar cuando cambia el tipo de documento
			$('#tipo_dte').on('change', toggleReceptorFields);
		});
		</script>
	@endsection
