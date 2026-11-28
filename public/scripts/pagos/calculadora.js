var calculadora = {};

function Calculadora() {
    var self = this;

    self.initTasas = () => {
		$("#prestamo_id").change(function() {
			cuota = parseFloat($("#prestamo_id option:selected").attr('data-cuota'));
			cuota_acordada = parseFloat($("#prestamo_id option:selected").attr('data-cuota-acordada'));			
			capital_pendiente = parseFloat($("#prestamo_id option:selected").attr('data-capital-pendiente'));
			mora = parseFloat($("#prestamo_id option:selected").attr('data-mora'));
			mora_pendiente = parseFloat($("#prestamo_id option:selected").attr('data-mora-pendiente'));
			multa = parseFloat($("#prestamo_id option:selected").attr('data-multa'));
			multa_pendiente = parseFloat($("#prestamo_id option:selected").attr('data-multa-pendiente'));
			saldo = parseFloat($("#prestamo_id option:selected").attr('data-saldo'));
			interes = parseFloat($("#prestamo_id option:selected").attr('data-interes'));
			interes_pendiente = parseFloat($("#prestamo_id option:selected").attr('data-interes-pendiente'));
			dias = parseInt($("#prestamo_id option:selected").attr('data-dias-transcurridos'));
			fecha = $("#prestamo_id option:selected").attr('data-fecha');
			correo = $("#prestamo_id option:selected").attr('data-correo');
			departamentoStr = $("#prestamo_id option:selected").attr('data-departamento');
			distrito = $("#prestamo_id option:selected").attr('data-distrito');
			cliente = $("#prestamo_id option:selected").attr('data-cliente');
			indiceConversion = parseFloat($("#prestamo_id option:selected").attr('data-indice_conversion'));
			diasPlazoLinea = indiceConversion > 0 ? parseInt(365 / indiceConversion, 10) : 0;
			self.calculateMissingData(cliente,departamentoStr,correo,distrito)
			self.establecerPlazoCredito(diasPlazoLinea);
			
			cuotaTotal = parseFloat(cuota) + parseFloat(multa) + parseFloat(mora) + parseFloat(capital_pendiente)  + parseFloat(interes) + parseFloat(mora_pendiente)
parseFloat(multa_pendiente);
			//$("#cuota").val(cuotaTotal.toFixed(2));
			$("#h3_cuota_acordada").html(cuota_acordada.toFixed(2));
			$('#chk_dispensa_multa').prop('checked', false);
			self.toggleMoraMultaInputs();
			$("#h3_saldo_anterior").html(saldo.toFixed(2));
			$("#h3_capital").html((cuota == 0 ? capital_pendiente : cuota - interes).toFixed(2));
			$("#hdn_capital").val((cuota == 0 ? capital_pendiente : cuota - (interes + interes_pendiente)).toFixed(2));
			$("#h3_interes").html(interes.toFixed(2));
			$("#h3_proxma_fecha").html(fecha);
			$("#h3_total_pagar").html((cuotaTotal).toFixed(2));
			$("#h3_deuda_total").html((saldo + interes + multa + mora+ multa_pendiente + mora_pendiente ).toFixed(2));
			$("#h3_dias_transcurridos").html(dias);
			$("#h3_total_pagar").html(self.initCalculadora());
		});
	}

	self.diasPlazoLinea = 0;

	self.actualizarCamposPagoDte = (establecerPlazoPorDefecto) => {
		var esCredito = $('#condicion_operacion').val() === '2';
		var plazoPago = $('#plazo_pago');
		var periodoPago = $('#periodo_pago');

		if (!esCredito) {
			plazoPago.val('').prop('disabled', true).trigger('change.select2');
			periodoPago.val('').prop('disabled', true);
			return;
		}

		plazoPago.prop('disabled', false);
		if (establecerPlazoPorDefecto && !plazoPago.val()) {
			plazoPago.val('01').trigger('change.select2');
		}

		if (!plazoPago.val()) {
			periodoPago.val('').prop('disabled', true);
			return;
		}

		periodoPago.prop('disabled', false);
		if (!periodoPago.val() && self.diasPlazoLinea > 0) {
			periodoPago.val(self.diasPlazoLinea);
		}
	}

	self.establecerPlazoCredito = (diasPlazoLinea) => {
		self.diasPlazoLinea = diasPlazoLinea > 0 ? diasPlazoLinea : 0;
		if (self.diasPlazoLinea === 0) {
			$('#periodo_pago').val('');
		} else if ($('#condicion_operacion').val() === '2' && $('#plazo_pago').val() === '01') {
			$('#periodo_pago').val(self.diasPlazoLinea);
		}
		self.actualizarCamposPagoDte(false);
	}

	self.initDatosPagoDte = () => {
		$('#condicion_operacion').on('change', function() {
			self.actualizarCamposPagoDte($(this).val() === '2');
		});
		$('#plazo_pago').on('change', function() {
			self.actualizarCamposPagoDte(false);
		});
		self.actualizarCamposPagoDte(true);
	}

	self.calculateMissingData =(cliente,departamentoStr,correo,distrito)=>{
		
		var missingData = $("#missing-data")
var mensaje = "";
var departamento = parseInt(departamentoStr, 10);


if (correo.length==0) {
    mensaje += "<p>FALTA EL CORREO</p>";
}

if (isNaN(departamento) || departamento <= 0) {
    mensaje += "<p>FALTA EL DOMICILIO</p>";
}

if (!distrito || parseInt(distrito, 10) <= 0) {
    mensaje += "<p>FALTA EL DISTRITO</p>";
}

   
if (mensaje !== "") {
    mensaje += `<p><a href="${url}clientes/${cliente}/edit">Completar información</a></p>`;
    
 
    missingData.html(mensaje).removeClass("hidden");
} else {
 
    missingData.addClass("hidden").html("");
}
	}


    self.initCalculadora = () => {
    		monto = $("#prestamo_id option:selected").data("monto");
			cuotas = $("#prestamo_id option:selected").data("cuotas");			
			tasa_anual = $("#prestamo_id option:selected").data("tasa");
			indice_conversion = $("#prestamo_id option:selected").data('indice_conversion');
			tasa = tasa_anual / 100;
	        dividendo = (tasa / indice_conversion) * monto;
	        divisor = 1 - Math.pow((1 + (tasa / indice_conversion)), (-1 * Math.abs(cuotas)));
	        monto_cuota = dividendo / divisor;
	        cuota = monto_cuota.toFixed(2);
	        periodo = parseInt(365 / indice_conversion);
	        var fecha_actual = $("#prestamo_id option:selected").val() > 0 ? new Date($("#prestamo_id option:selected").data("fecha-inicio")) : new Date();
	        var fecha_reactual = new Date();
			var fecha_pago = fecha_actual;
			tasa = (tasa_anual / 100) / 365;
			capital = parseFloat(0);
			saldo_a_la_fecha = 0;	
					
	        for (var i = 0 ; i < cuotas; i++) {
				fecha_pago.setDate(fecha_actual.getDate() + periodo);				
		        montoActual = parseFloat(monto) - parseFloat(capital);
		        interes = (parseFloat(montoActual) * parseFloat(tasa) * parseFloat(periodo)).toFixed(2);
		        capitalCuota = (parseFloat(cuota) - parseFloat(interes)).toFixed(2);
		        capital += parseFloat(capitalCuota);
		        saldo = (parseFloat(monto) - parseFloat(capital)).toFixed(2);
		    
		        if(fecha_pago <= fecha_reactual){

		        	saldo_a_la_fecha = saldo
		        }
		        fecha_actual = fecha_pago;		        
		        if(cuotas == i +1) {
		        	capitalCuota = (parseFloat(capitalCuota) + parseFloat(saldo)).toFixed(2);
		        	cuota = (parseFloat(capitalCuota) + parseFloat(interes)).toFixed(2);
		        	saldo = 0;
		        }		    
	        }
	        loquedebe = parseInt($("#h3_deuda_total").html()) - saldo_a_la_fecha;
        return loquedebe.toFixed(2);
	}

	self.initCookies = () => {
        if (Cookies.get("fecha_pagos") != null) {
            $("#fecha").val(Cookies.get("fecha_pagos"));
        }
        else {
        	Cookies.set("fecha_pagos", $("#fecha").val());
        }
    }

    self.initFecha = () => {
    	$("#fecha").change(function() {
    		Cookies.set("fecha_pagos", $("#fecha").val());
    	});
    }

    self.initSubmitForm = () =>{
    	$("form").submit(function(e){
			var cobrador = $('#cobrador_id').val();
			if (!cobrador || !/^\d+$/.test(cobrador)) {
				e.preventDefault();
				alert("Debe seleccionar un cobrador antes de guardar un pago.");
				$('#cobrador_id').select2('open');
				return false;
			}

			var distrito = $("#prestamo_id option:selected").attr('data-distrito');
			if (!distrito || parseInt(distrito, 10) <= 0) {
				e.preventDefault();
				alert("Debe registrar el distrito del cliente antes de guardar un pago.");
				return false;
			}

			if ($('#chk_dispensa_multa').is(':checked')) {
				var r = confirm("Esta seguro que desea generar un pago directo a capital?");
				if (!r) {
					e.preventDefault();
					return false;
				}
			}

			if(cuotaTotal < $("#cuota").val()){
				//alert("El monto de la cuota no puede superar el monto total del prestamo");
				var r = confirm("Esta seguro de ingresar esta cantidad mayor al monto del prestamo?");
				if(r) {
					return true;
				} else {
					return false;
				}
				
			}
			else{
				return true;
			}
			return false;
		});
    }

    self.toggleMoraMultaInputs = () => {
        var isDirectToCapital = $('#chk_dispensa_multa').is(':checked');
        var moraInput = $('#mora');
        var multaInput = $('#multa');

        if (isDirectToCapital) {
            moraInput.val('0').prop('disabled', true);
            multaInput.val('0').prop('disabled', true);
        } else {
            moraInput.prop('disabled', false);
            multaInput.prop('disabled', false);
            var moraValue = parseFloat($('#prestamo_id option:selected').attr('data-mora')) || 0;
            var moraPendiente = parseFloat($('#prestamo_id option:selected').attr('data-mora-pendiente')) || 0;
            var multaValue = parseFloat($('#prestamo_id option:selected').attr('data-multa')) || 0;
            var multaPendiente = parseFloat($('#prestamo_id option:selected').attr('data-multa-pendiente')) || 0;
            moraInput.val((moraValue + moraPendiente).toFixed(2));
            multaInput.val((multaValue + multaPendiente).toFixed(2));
        }
    }

    self.initCheckbox = () => {
        $('#chk_dispensa_multa').on('change', function() {
            self.toggleMoraMultaInputs();
        });
    }

    function init() {}

    init();

    return self;

}
$(document).ready(function () {
	$('form').trigger("reset");
	$("#prestamo_id").select2();
    calculadora = new Calculadora();
    calculadora.initTasas();
    calculadora.initCalculadora();
    calculadora.initCookies();
    calculadora.initFecha();
    calculadora.initSubmitForm();
    calculadora.initCheckbox();
	calculadora.initDatosPagoDte();
    $('#select2-cobrador_id-container').attr('tabindex', 0);
});
