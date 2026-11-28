var clientemh = {};

function ClienteMH() {
    var self = this;

    self.initSelectMunicipio = () => {
		$("#departamento_id").change(function() {
            const codigo = $("#departamento_id option:selected").data("codigo");
			$.get(url + "clientes/getMHMunicipios",
                { departamento_id: codigo},
                function(data) {
                    var municipio = $('#municipio_id');
                    municipio.empty();
                    municipio.append("<option>-- Seleccione una opcion --</option>");
                    $.each(data, function(index, element) {
						municipio.append("<option value='"+ element.id + "' data-codigo='" + element.codigo + "'>" + element.nombre + "</option>");
					});
					$('#distrito_id').empty().append("<option value=''>-- Seleccione una opción --</option>");
					$(".select2").select2();
				});
		});
	}

	self.initSelectDistrito = () => {
		$("#municipio_id").change(function() {
			const codigo = $("#municipio_id option:selected").data("codigo");
			const departamentoCodigo = $("#departamento_id option:selected").data("codigo");
			const distrito = $('#distrito_id');
			distrito.empty().append("<option value=''>-- Seleccione una opción --</option>");
			if (!codigo) {
				return;
			}
			$.get(url + "clientes/getMHDistritos", { departamento_codigo: departamentoCodigo, municipio_codigo: codigo }, function(data) {
				$.each(data, function(index, element) {
					distrito.append("<option value='" + element.id + "'>" + element.nombre + "</option>");
				});
				distrito.trigger('change.select2');
			});
		});
	}

    function init() {}

    init();

    return self;

}
$(document).ready(function () {
    clientemh = new ClienteMH();
    clientemh.initSelectMunicipio();
	clientemh.initSelectDistrito();
});
