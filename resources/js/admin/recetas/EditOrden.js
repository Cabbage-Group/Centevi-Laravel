import React, { useEffect, useState } from 'react';
import { useSelector, useDispatch } from 'react-redux';
import { Formik, Form, Field, ErrorMessage } from 'formik';
import { createOrdenes, updateOrden } from '../../redux/features/ordenes/ordenesSlice';
import { fetchSucursales } from '../../redux/features/sucursales/sucursalesSlice';
import { useParams, useNavigate, Link, useLocation } from 'react-router-dom';
import Swal from 'sweetalert2';
import * as Yup from 'yup';
import { Col, Input, Row, Select, Spin, Button, Checkbox } from 'antd';
import TextArea from 'antd/es/input/TextArea';
import ClientePacienteSelect, { esCliente, esPaciente, useSyncClientePaciente } from './ClientePacienteSelect';
import { CloseCircleTwoTone, LoadingOutlined } from '@ant-design/icons';
import { EyeOutlined } from '@ant-design/icons';
import moment from 'moment';
import { fetchCristales } from '../../redux/features/cristales/cristalesSlice';
import { fetchMateriales } from '../../redux/features/materiales/materialesSlice';
import { fetchTratamientos } from '../../redux/features/tratamientos/tratamientosSlice';
import { fetchTiposAros } from '../../redux/features/tipos-aros/tiposArosSlice';
import { fetchMarcas } from '../../redux/features/marcas/marcasSlice';
import { fetchMarcasOnefit } from '../../redux/features/marcas-onefit/marcasOnefitSlice';
import { fetchMarcasOnefitMed } from '../../redux/features/marcas-onefit-med/marcasOnefitMedSlice';
import { actualizarAnticiposRecientes, fetchAnticiposDisponibles, fetchAnticiposOrden, guardarAnticipos } from '../../redux/features/anticipos/anticiposSlice';
import { fetchInterfuerzaQuoteById } from '../../redux/features/interfuerza/interfuerzaQuotes/interfuerzaQuotesSlice';
import { fetchPacienteByCodigoInterfuerza } from '../../redux/features/pacientes/pacientesSlice';
import CotizacionInterfuerzaResumen from './components/CotizacionInterfuerzaResumen';
import OrdenRelacionadaSelect from './components/OrdenRelacionadaSelect';

const toMonto = (v) => {
  const n = Number(String(v ?? '').replace(/,/g, ''));
  return v === undefined || v === null || v === '' || Number.isNaN(n) ? 0 : n;
};



const ONE_FIT_INITIAL = {
  poder_od: '', dia_od: '', edge_od: '', pfsd_od: '', cb_od: '', ct_od: '',
  poder_oi: '', dia_oi: '', edge_oi: '', pfsd_oi: '', cb_oi: '', ct_oi: '',
};

const ONE_FIT_MED_INITIAL = {
  sag_od: '', poder_od: '', dia_od: '', mid_od: '', lim_od: '', pfsd_od: '', edg_od: '', ct_od: '',
  sag_oi: '', poder_oi: '', dia_oi: '', mid_oi: '', lim_oi: '', pfsd_oi: '', edg_oi: '', ct_oi: '',
};

const EditOrden = ({
  fecha_solicitud,
  pacientesData,
  pacienteOrden,
  status,
  statusPacienteOrden
}) => {
  const isLoading = status === "loading" || statusPacienteOrden === "loading";
  const dispatch = useDispatch();
  const navigate = useNavigate();
  const { orderId } = useParams();
  const { pacientes_options_selecteds } = useSelector((state) => state.pacientes);
  const { sucursales_option_selects } = useSelector((state) => state.sucursales);
  const { usuario } = useSelector((state) => state.auth);
  const { usuarios_doctores_options_selecteds } = useSelector((state) => state.usuarios);
  const { cristales_options_selecteds } = useSelector((state) => state.cristales)
  const { materiales_options_selecteds } = useSelector((state) => state.materiales)
  const { tratamientos_options_selecteds } = useSelector((state) => state.tratamientos)
  const { tipo_aro_options_selecteds } = useSelector((state) => state.tiposAros)
  const { marcas_options_selecteds } = useSelector((state) => state.marcas)
  const [selectedPaciente, setSelectedPaciente] = useState(null);

  const [selectedCliente, setSelectedCliente] = useState(null);
  const { inicializar: inicializarSyncCliente, debeSincronizar } = useSyncClientePaciente();
  const opcionPacientePorId = (id) => pacientes_options_selecteds.find((o) => o.value === id);
  const aplicarPaciente = (value, setFieldValue) => {
    setSelectedPaciente(value);
    setFieldValue('id_paciente', value);
  };
  const aplicarCliente = (value, setFieldValue) => {
    setSelectedCliente(value);
    setFieldValue('id_cliente', value);
  };
  const handleClienteChange = (value, setFieldValue) => {
    aplicarCliente(value, setFieldValue);
    if (debeSincronizar('cliente') && esPaciente(opcionPacientePorId(value))) {
      aplicarPaciente(value, setFieldValue);
    }
  };
  const handlePacienteChange = (value, setFieldValue) => {
    aplicarPaciente(value, setFieldValue);
    if (debeSincronizar('paciente') && esCliente(opcionPacientePorId(value))) {
      aplicarCliente(value, setFieldValue);
    }
  };
  const [selectedSucursal, setSelectedSucursal] = useState('');
  const [telefono, setTelefono] = useState('');
  const [cedula, setCedula] = useState('');
  const [isLeftEye, setIsLeftEye] = useState(false);
  const [isLeftEyeMaterial, setIsLeftEyeMaterial] = useState(false);
  const [isLeftEyeTratamientos, setIsLeftEyeTratamientos] = useState(false);
  const [lenteContacto, setLenteContacto] = useState(false);
  const [nombrePaciente, setNombrePaciente] = useState('');
  const [selectedMarca, setSelectedMarca] = useState('');
  const [selectedMarcaOI, setSelectedMarcaOI] = useState('');
  const [serviciosRealizados, setServiciosRealizados] = useState([]);
  const [tipoCorredor, setTipoCorredor] = useState('');
  const [materialesSeleccionados, setMaterialesSeleccionados] = useState([]);
  const [tratamientosFiltros, setTratamientosFiltros] = useState([]);
  const [aroCentevi, setAroCentevi] = useState(false);
  const [tipoAro, setTipoAro] = useState('');
  const [doctorSeleccionado, setDoctorSeleccionado] = useState('')
  const [tieneFactura, setTieneFactura] = useState(false);
  const [tipoLente, setTipoLente] = useState('aro');
  const esAro = tipoLente === 'aro';
  const esOneFit = tipoLente === 'onefit';
  const esOneFitMed = tipoLente === 'onefitmed';

  // Re-consulta de cotización en Interfuerza
  const [cotizacionInterfuerza, setCotizacionInterfuerza] = useState(null);
  const [loadingCotizacion, setLoadingCotizacion] = useState(false);
  const [anticiposCotizacion, setAnticiposCotizacion] = useState([]);
  const [montosAnticipos, setMontosAnticipos] = useState({});
  const [cotizacionRefrescada, setCotizacionRefrescada] = useState(false);

  const handleMontoAnticipoChange = (idAnticipo, monto) => {
    setMontosAnticipos((prev) => ({ ...prev, [idAnticipo]: monto }));
  };

  const handleConsultarCotizacion = async (nroCotizacion) => {
    const nro = (nroCotizacion ?? '').trim();
    if (!nro) {
      Swal.fire({ icon: 'warning', title: 'Sin cotización', text: 'Ingrese un número de cotización.' });
      return;
    }

    setLoadingCotizacion(true);
    try {
      const data = await dispatch(fetchInterfuerzaQuoteById(nro)).unwrap();
      const quote = data?.interfuerza?.[0]?.Quote;
      if (!quote) {
        Swal.fire({ icon: 'warning', title: 'No encontrada', text: `No se encontró la cotización ${nro} en Interfuerza.` });
        return;
      }

      // Paciente dueño de la cotización (para traer sus anticipos)
      let pacienteId = selectedPaciente || pacienteOrden?.id_paciente;
      if (quote.Cliente) {
        try {
          const res = await dispatch(fetchPacienteByCodigoInterfuerza(quote.Cliente)).unwrap();
          pacienteId = res?.data?.[0]?.id_paciente || pacienteId;
        } catch (e) { /* se usa el paciente de la orden */ }
      }

      const [aplicados, disponibles] = await Promise.all([
        dispatch(fetchAnticiposOrden(orderId)).unwrap().catch(() => []),
        pacienteId
          ? dispatch(fetchAnticiposDisponibles(pacienteId)).unwrap().catch((error) => {
            if (error?.limite_excedido) {
              Swal.fire({ icon: 'warning', title: 'Límite excedido', text: error.message });
            }
            return [];
          })
          : Promise.resolve([]),
      ]);

      // Unir anticipos ya aplicados a esta orden con los disponibles (nuevos incluidos)
      const mapa = new Map();
      (Array.isArray(disponibles) ? disponibles : []).forEach((a) => mapa.set(a.id_anticipo, { ...a }));
      (Array.isArray(aplicados) ? aplicados : []).forEach((a) => {
        mapa.set(a.id_anticipo, { ...(mapa.get(a.id_anticipo) || {}), ...a });
      });
      const lista = Array.from(mapa.values()).sort((a, b) => String(a.fecha).localeCompare(String(b.fecha)));

      // Precarga de montos ya aplicados, recortados al nuevo total
      const nuevoTotal = toMonto(quote.Total);
      let restante = Math.round(nuevoTotal * 100);
      const montos = {};
      (Array.isArray(aplicados) ? aplicados : []).forEach((a) => {
        const cents = Math.min(Math.round(toMonto(a.monto_aplicado) * 100), Math.round(toMonto(a.disponible) * 100), Math.max(restante, 0));
        if (cents > 0) {
          montos[a.id_anticipo] = cents / 100;
          restante -= cents;
        }
      });

      const aplicadosIds = new Set((Array.isArray(aplicados) ? aplicados : []).map((a) => a.id_anticipo));
      const nuevos = lista.filter((a) => !aplicadosIds.has(a.id_anticipo) && toMonto(a.disponible) > 0);
      const totalAnterior = toMonto(pacienteOrden?.cotizacion_total);

      setCotizacionInterfuerza(data);
      setAnticiposCotizacion(lista);
      setMontosAnticipos(montos);
      setCotizacionRefrescada(true);

      const cambios = [];
      if (Math.round(totalAnterior * 100) !== Math.round(nuevoTotal * 100)) {
        cambios.push(`Total: <b>$${totalAnterior.toFixed(2)}</b> → <b>$${nuevoTotal.toFixed(2)}</b>`);
      } else {
        cambios.push(`Total sin cambios: <b>$${nuevoTotal.toFixed(2)}</b>`);
      }
      if (quote.Status && quote.Status !== pacienteOrden?.cotizacion_estado) {
        cambios.push(`Estado: <b>${pacienteOrden?.cotizacion_estado || '-'}</b> → <b>${quote.Status}</b>`);
      }
      cambios.push(nuevos.length > 0
        ? `Anticipos nuevos disponibles: <b>${nuevos.length}</b>`
        : 'No hay anticipos nuevos.');

      Swal.fire({
        icon: 'info',
        title: 'Cotización consultada',
        html: `${cambios.join('<br/>')}<br/><br/>Revise los montos de anticipos y presione <b>Editar Receta</b> para guardar los cambios.`,
      });
    } catch (error) {
      Swal.fire({ icon: 'error', title: 'Error', text: error?.message || 'No se pudo consultar la cotización en Interfuerza.' });
    } finally {
      setLoadingCotizacion(false);
    }
  };


  const {
    marcas_one_fit_options_selecteds,
  } = useSelector((state) => state.marcasOnefit);
  const {
    marcas_one_fit_med_options_selecteds,
  } = useSelector((state) => state.marcasOnefitMed);

  const [oneFitValues, setOneFitValues] = useState(ONE_FIT_INITIAL);
  const handleOneFitChange = (field) => (e) => {
    const { value } = e.target;
    setOneFitValues((prev) => ({ ...prev, [field]: value }));
  };

  const [oneFitMedValues, setOneFitMedValues] = useState(ONE_FIT_MED_INITIAL);

  const handleOneFitMedChange = (field) => (e) => {
    const { value } = e.target;
    setOneFitMedValues((prev) => ({ ...prev, [field]: value }));
  };

  const marcasOptions = (() => {
    switch (tipoLente) {
      case 'contacto':
        return marcas_options_selecteds || [];

      case 'onefit':
        return marcas_one_fit_options_selecteds || [];

      case 'onefitmed':
        return marcas_one_fit_med_options_selecteds || [];

      default:
        return [];
    }
  })();


  const extraerPorOjo = (lista) => {
    const od = lista.find((item) => item.ojo === "Ojo Derecho");
    const oi = lista.find((item) => item.ojo === "Ojo Izquierdo");
    return {
      od: od ? od.label : "",
      oi: oi ? oi.label : "",
    };
  };

  const [formValues, setFormValues] = useState({
    nro_orden: '',
    nro_orden_id: '',
    nro_cotizacion: '',
    es_cortesia: false,
    id_orden_relacionada: null,
    id_paciente: '',
    id_sucursal: '',
    esfera_od: '',
    esfera_oi: '',
    cilindro_od: '',
    cilindro_oi: '',
    eje_od: '',
    eje_oi: '',
    add_od: '',
    add_oi: '',
    prisma_od: '',
    prisma_oi: '',
    distancia_od: '',
    distancia_oi: '',
    altura_od: '',
    altura_oi: '',
    tipo_cristal_od: '',
    tipo_cristal_oi: '',
    tipo_corredor: '',
    material_od: '',
    material_oi: '',
    tratamientos_od: '',
    tratamientos_oi: '',
    aro_centevi: '',
    aro_propio: '',
    codigo: '',
    color: '',
    marca: '',
    marca_oi: '',
    tipo_aro: '',
    observaciones: '',
    doctor: '',
    l_uno: '',
    l_dos: '',
    l_tres: '',
    l_cuatro: '',
    l_cinco: '',
    lenteContacto: false,
    nro_factura: '',
    tieneFactura: 0,
  });

  useEffect(() => {
    if (pacienteOrden) {
      setSelectedPaciente(pacienteOrden?.id_paciente);
      setSelectedCliente(pacienteOrden?.id_cliente || pacienteOrden?.id_paciente);
      inicializarSyncCliente(pacienteOrden?.id_cliente, pacienteOrden?.id_paciente);
      setSelectedSucursal(pacienteOrden?.id_sucursal);
      setDoctorSeleccionado(pacienteOrden?.doctor);
      setTipoAro(pacienteOrden?.tipo_aro);
      setSelectedMarca(pacienteOrden?.marca);
      setSelectedMarcaOI(pacienteOrden?.marca_oi);
      setLenteContacto(pacienteOrden?.lente_contacto)
      setTieneFactura(pacienteOrden.nro_factura || false);
      const tipo = pacienteOrden?.tipo_lente || 'aro';
      setTipoLente(tipo);
      setOneFitValues({
        poder_od: pacienteOrden?.poder_od || '',
        poder_oi: pacienteOrden?.poder_oi || '',
        dia_od: pacienteOrden?.dia_od || '',
        dia_oi: pacienteOrden?.dia_oi || '',
        edge_od: pacienteOrden?.edge_od || '',
        edge_oi: pacienteOrden?.edge_oi || '',
        pfsd_od: pacienteOrden?.pfsd_od || '',
        pfsd_oi: pacienteOrden?.pfsd_oi || '',
        cb_od: pacienteOrden?.cb_od || '',
        cb_oi: pacienteOrden?.cb_oi || '',
        ct_od: pacienteOrden?.ct_od || '',
        ct_oi: pacienteOrden?.ct_oi || '',
      });

      setOneFitMedValues({
        sag_od: pacienteOrden?.sag_od || '',
        sag_oi: pacienteOrden?.sag_oi || '',
        poder_od: pacienteOrden?.poder_od || '',
        poder_oi: pacienteOrden?.poder_oi || '',
        dia_od: pacienteOrden?.dia_od || '',
        dia_oi: pacienteOrden?.dia_oi || '',
        mid_od: pacienteOrden?.mid_od || '',
        mid_oi: pacienteOrden?.mid_oi || '',
        lim_od: pacienteOrden?.lim_od || '',
        lim_oi: pacienteOrden?.lim_oi || '',
        pfsd_od: pacienteOrden?.pfsd_od || '',
        pfsd_oi: pacienteOrden?.pfsd_oi || '',
        edg_od: pacienteOrden?.edg_od || '',
        edg_oi: pacienteOrden?.edg_oi || '',
        ct_od: pacienteOrden?.ct_od || '',
        ct_oi: pacienteOrden?.ct_oi || '',
      });
      setServiciosRealizados([
        pacienteOrden?.tipo_cristal_od ? {
          value: pacienteOrden.tipo_cristal_od,
          label: pacienteOrden.tipo_cristal_od,
          ojo: "Ojo Derecho"
        }
          : null,
        pacienteOrden?.tipo_cristal_oi ?
          {
            value: pacienteOrden.tipo_cristal_oi,
            label: pacienteOrden.tipo_cristal_oi,
            ojo: "Ojo Izquierdo"
          }
          : null,
      ].filter(Boolean));
      setMaterialesSeleccionados([
        pacienteOrden?.material_od ? {
          value: pacienteOrden?.material_od,
          label: pacienteOrden?.material_od,
          ojo: "Ojo Derecho"
        } : null,
        pacienteOrden?.material_oi ? {
          value: pacienteOrden?.material_oi,
          label: pacienteOrden?.material_oi,
          ojo: "Ojo Izquierdo"
        } : null,
      ].filter(Boolean));
      setTratamientosFiltros([
        pacienteOrden?.tratamientos_od ? {
          value: pacienteOrden?.tratamientos_od,
          label: pacienteOrden?.tratamientos_od,
          ojo: "Ojo Derecho"
        } : null,
        pacienteOrden?.tratamientos_oi ? {
          value: pacienteOrden?.tratamientos_oi,
          label: pacienteOrden?.tratamientos_oi,
          ojo: "Ojo Izquierdo"
        } : null,
      ].filter(Boolean));
      setTipoCorredor(pacienteOrden.tipo_corredor);
      setFormValues((prevValues) => ({
        ...prevValues,
        tipo_lente: pacienteOrden.tipo_lente || 'aro',
        nro_orden: pacienteOrden.nro_orden || '',
        nro_orden_id: pacienteOrden.nro_orden_id || '',
        nro_cotizacion: pacienteOrden.nro_cotizacion && String(pacienteOrden.nro_cotizacion) !== '0' ? String(pacienteOrden.nro_cotizacion) : '',
        es_cortesia: Number(pacienteOrden.es_cortesia) === 1,
        id_orden_relacionada: pacienteOrden.id_orden_relacionada || null,
        nro_factura: pacienteOrden.nro_factura || '',
        id_paciente: pacienteOrden.id_paciente || '',
        id_cliente: pacienteOrden.id_cliente || pacienteOrden.id_paciente || '',
        id_sucursal: pacienteOrden.id_sucursal || '',
        esfera_od: pacienteOrden.esfera_od || '',
        esfera_oi: pacienteOrden.esfera_oi || '',
        cilindro_od: pacienteOrden.cilindro_od || '',
        cilindro_oi: pacienteOrden.cilindro_oi || '',
        eje_od: pacienteOrden.eje_od || '',
        eje_oi: pacienteOrden.eje_oi || '',
        add_od: pacienteOrden.add_od || '',
        add_oi: pacienteOrden.add_oi || '',
        prisma_od: pacienteOrden.prisma_od || '',
        prisma_oi: pacienteOrden.prisma_oi || '',
        distancia_od: pacienteOrden.distancia_od || '',
        distancia_oi: pacienteOrden.distancia_oi || '',
        altura_od: pacienteOrden.altura_od || '',
        altura_oi: pacienteOrden.altura_oi || '',
        tipo_cristal_od: '',
        tipo_cristal_oi: '',
        material_od: '',
        material_oi: '',
        tratamientos_od: '',
        tratamientos_oi: '',
        aro_centevi: pacienteOrden.aro_centevi || '',
        aro_propio: pacienteOrden.aro_propio || '',
        codigo: pacienteOrden.codigo || '',
        color: pacienteOrden.color || '',
        marca: pacienteOrden.marca || '',
        marca_oi: pacienteOrden.marca || '',
        tipo_aro: pacienteOrden.tipo_aro || '',
        observaciones: pacienteOrden.observaciones || '',
        doctor: pacienteOrden.doctor || '',
        l_uno: pacienteOrden.l_uno || '',
        l_dos: pacienteOrden.l_dos || '',
        l_tres: pacienteOrden.l_tres || '',
        l_cuatro: pacienteOrden.l_cuatro || '',
        l_cinco: pacienteOrden.l_cinco || '',
        lenteContacto: Boolean(pacienteOrden.lente_contacto),

      }));
    }
  }, [pacienteOrden]);

  // Total vigente de la cotización: la consultada en esta edición, o la guardada si el nro. no cambió
  const nroCotizacionOriginal = pacienteOrden?.nro_cotizacion && String(pacienteOrden.nro_cotizacion) !== '0' ? String(pacienteOrden.nro_cotizacion) : '';
  const obtenerTotalCotizacion = (nro) => {
    const nroLimpio = String(nro ?? '').trim();
    if (!nroLimpio) return 0;
    if (cotizacionRefrescada) return Number(String(cotizacionInterfuerza?.interfuerza?.[0]?.Quote?.Total ?? '').replace(/,/g, '')) || 0;
    if (nroLimpio === nroCotizacionOriginal) return Number(pacienteOrden?.cotizacion_total) || 0;
    return null; // cotización cambiada y no consultada
  };

  const validationSchema = Yup.object().shape({
    id_paciente: Yup.number().nullable()
      .integer("Debe ser un número entero")
      .typeError("Debe ser un número")
      .required("Seleccione un paciente"),
    id_sucursal: Yup.number().nullable()
      .integer("Debe ser un número entero")
      .typeError("Debe ser un número")
      .required("Seleccione un sucursal"),
    elaborado_por: Yup.number().nullable(),
    aro_centevi: Yup.number().oneOf([0, 1]),
    aro_propio: Yup.number().oneOf([0, 1]),
    tipo_aro: Yup.string().when('lenteContacto', {
      is: false,
      then: (schema) => schema.required("Seleccione un tipo de aro"),
      otherwise: (schema) => schema.notRequired(),
    }),
    doctor: Yup.string()
      .nullable()
      .required("Seleccione un doctor"),
    es_cortesia: Yup.boolean(),
    id_orden_relacionada: Yup.number().nullable().integer("Orden inválida"),
    nro_cotizacion: Yup.string().nullable().when('es_cortesia', {
      is: true,
      then: (schema) => schema.notRequired()
        .test('cortesia-cargando', 'Espere a que cargue la cotización', () => !loadingCotizacion)
        .test('cortesia-consultar', 'Consulte la cotización para validar su monto', (value) => !(value ?? '').trim() || obtenerTotalCotizacion(value) !== null)
        .test('cortesia-monto-cero', 'Una orden de cortesía solo admite una cotización con monto 0.00', (value) => !(value ?? '').trim() || !(obtenerTotalCotizacion(value) > 0)),
      otherwise: (schema) => schema.required("Coloque un número de cotización"),
    }),
    nro_factura: Yup.string().when('tieneFactura', {
      is: (val) => val === true || val === 1,
      then: (schema) => schema.required("Coloque un número de factura"),
      otherwise: (schema) => schema.notRequired(),
    }),
    marca: Yup.string().when('tipo_lente', {
      is: (val) => val !== 'aro',
      then: (schema) => schema.test(
        'at-least-one-marca',
        'Debe seleccionar al menos una marca',
        function (value) {
          const { marca_oi } = this.parent;
          return !!(value || marca_oi);
        }
      ),
      otherwise: (schema) => schema.notRequired(),
    }),
    marca_oi: Yup.string().when('tipo_lente', {
      is: (val) => val !== 'aro',
      then: (schema) => schema.test(
        'at-least-one-marca',
        'Debe seleccionar al menos una marca',
        function (value) {
          const { marca } = this.parent;
          return !!(value || marca);
        }
      ),
      otherwise: (schema) => schema.notRequired(),
    }),
  });

  const toggleEye = () => {
    setIsLeftEye(!isLeftEye);
  };

  const toggleEyeMaterial = () => {
    setIsLeftEyeMaterial(!isLeftEyeMaterial);
  };

  const toggleEyeTratamientos = () => {
    setIsLeftEyeTratamientos(!isLeftEyeTratamientos);
  };

  const handleSelectChange = (value, option) => {
    const newEntry = {
      ojo: isLeftEye ? "Ojo Izquierdo" : "Ojo Derecho",
      label: option.label,
    };
    const indexFind = serviciosRealizados.findIndex(servicio => servicio.ojo == newEntry.ojo)
    if (indexFind !== -1) {
      setServiciosRealizados((prev) =>
        prev.map((servicio, index) => (index === indexFind ? { ...servicio, ...newEntry } : servicio))
      );
    } else {
      setServiciosRealizados((prev) => {
        return [...prev, newEntry];
      });
    }
    setIsLeftEye(!isLeftEye);
  };

  const tipoCristalMultifocal = () => {
    return serviciosRealizados.some(servicio =>
      servicio.label.toLowerCase().includes("multifocal")
    );
  };

  const handleSelectChangeMaterial = (value, option) => {
    const newEntryMateriales = {
      ojo: isLeftEyeMaterial ? "Ojo Izquierdo" : "Ojo Derecho",
      label: option.label,
    };

    const indexFind = materialesSeleccionados.findIndex(material => material.ojo == newEntryMateriales.ojo)

    if (indexFind !== -1) {
      setMaterialesSeleccionados((prev) =>
        prev.map((material, index) => (index === indexFind ? { ...material, ...newEntryMateriales } : material))
      );
    } else {
      setMaterialesSeleccionados((prev) => {
        return [...prev, newEntryMateriales];
      });
    }

    setIsLeftEyeMaterial(!isLeftEyeMaterial);
  };

  const handleSelectChangeTratamientos = (value, option) => {
    const newEntryTratamientos = {
      ojo: isLeftEyeTratamientos ? "Ojo Izquierdo" : "Ojo Derecho",
      label: option.label,
    };

    const indexFind = tratamientosFiltros.findIndex(tratamiento => tratamiento.ojo == newEntryTratamientos.ojo)

    if (indexFind !== -1) {
      setTratamientosFiltros((prev) =>
        prev.map((tratamiento, index) => (index === indexFind ? { ...tratamiento, ...newEntryTratamientos } : tratamiento))
      );
    } else {
      setTratamientosFiltros((prev) => {
        return [...prev, newEntryTratamientos];
      });
    }

    setIsLeftEyeTratamientos(!isLeftEyeTratamientos);
  };

  useEffect(() => {
    if (pacienteOrden?.aro_centevi !== undefined) {
      setAroCentevi(pacienteOrden?.aro_centevi === 1);
    }
  }, [pacienteOrden]);

  useEffect(() => {
    if (selectedPaciente) {
      const pacienteSeleccionado = pacientesData.find(
        (paciente) => paciente.id_paciente === selectedPaciente
      );
      if (pacienteSeleccionado) {
        setTelefono(pacienteSeleccionado.celular || '');
        setCedula(pacienteSeleccionado.nro_cedula || '');
        setNombrePaciente(pacienteSeleccionado?.nombres || '');
      } else {
        setTelefono('');
        setCedula('');
      }
    } else {
      setTelefono('');
      setCedula('');
    }
  }, [selectedPaciente, pacientesData]);

  useEffect(() => {
    dispatch(fetchSucursales({ page: 1, limit: 100 }));
    dispatch(fetchCristales({}))
    dispatch(fetchMateriales({}))
    dispatch(fetchTratamientos({}))
    dispatch(fetchTiposAros({}))
    dispatch(fetchMarcas({}))
    dispatch(fetchMarcasOnefit({}));
    dispatch(fetchMarcasOnefitMed({}));
    dispatch(actualizarAnticiposRecientes({}))
      .unwrap()
      .catch(() => {
      });
  }, []);

  const handleSubmit = async (values) => {
    const totalCotizacionValidar = obtenerTotalCotizacion(values.nro_cotizacion);
    if (values.es_cortesia && String(values.nro_cotizacion ?? '').trim() && (totalCotizacionValidar === null || totalCotizacionValidar > 0)) {
      Swal.fire({
        icon: 'warning',
        title: 'Cotización no válida para cortesía',
        text: totalCotizacionValidar === null
          ? 'Consulte la cotización para validar que su monto sea 0.00.'
          : 'Una orden de cortesía solo puede tener una cotización con monto 0.00.',
      });
      return;
    }
    const cristalPorOjo = extraerPorOjo(serviciosRealizados);
    const materialPorOjo = extraerPorOjo(materialesSeleccionados);
    const tratamientoPorOjo = extraerPorOjo(tratamientosFiltros);
    const transformedValues = {
      ...values,
      id_paciente: selectedPaciente,
      id_cliente: selectedCliente || null,
      nro_cotizacion: String(values.nro_cotizacion ?? '').trim(),
      es_cortesia: values.es_cortesia ? 1 : 0,
      id_orden_relacionada: values.es_cortesia ? (values.id_orden_relacionada || null) : null,
      cotizacion_total_validar: totalCotizacionValidar ?? undefined,

      tipo_cristal_od: cristalPorOjo.od,
      tipo_cristal_oi: cristalPorOjo.oi,

      material_od: materialPorOjo.od,
      material_oi: materialPorOjo.oi,

      tratamientos_od: tratamientoPorOjo.od,
      tratamientos_oi: tratamientoPorOjo.oi,

      tipo_corredor: tipoCorredor,
      doctor: doctorSeleccionado,
      elaborado_por: usuario?.usuario?.id_usuario,
      lente_contacto: lenteContacto,
      tipo_lente: tipoLente,
      ...(esAro
        ? {
          aro_centevi: aroCentevi ? 1 : 0,
          aro_propio: aroCentevi ? 0 : 1,
          tipo_aro: tipoAro,
        }
        : {
          aro_centevi: 0,
          aro_propio: 0,
          tipo_aro: null,
        }),
      ...(esOneFit ? { ...oneFitValues } : {}),
      ...(esOneFitMed ? { ...oneFitMedValues } : {}),
      ...(tipoLente !== 'aro'
        ? {
          marca: selectedMarca || '',
          marca_oi: selectedMarcaOI || '',
        }
        : {}),
    };

    try {
      await dispatch(updateOrden({ id_orden: orderId, data: transformedValues })).unwrap();

      if (cotizacionRefrescada) {
        const aplicaciones = Object.entries(montosAnticipos)
          .map(([id_anticipo, monto_aplicado]) => ({ id_anticipo: Number(id_anticipo), monto_aplicado: Number(monto_aplicado) }))
          .filter((a) => a.monto_aplicado > 0);
        try {
          await dispatch(guardarAnticipos({ ordenId: orderId, aplicaciones })).unwrap();
        } catch (errorAnticipos) {
          await Swal.fire({
            icon: 'warning',
            title: 'Orden actualizada, pero los anticipos no se guardaron',
            text: errorAnticipos?.message || 'Revise los anticipos e intente nuevamente.',
          });
        }
      }

      Swal.fire({
        icon: 'success',
        title: 'pacienteOrden Actualizada',
        text: 'La pacienteOrden se ha actualizado exitosamente.',
      }).then(() => {
        navigate(-1);
      });
    } catch (error) {
      Swal.fire({
        icon: 'error',
        title: 'Error',
        text: (error?.respuesta === false && error?.mensaje && error.mensaje !== 'Errores de validación')
          ? error.mensaje
          : 'Hubo un problema al actualizar la receta. Por favor, intenta de nuevo',
      });
    }
  };

  const antIcon = (
    <LoadingOutlined
      style={{
        fontSize: 40,
        color: "#52c41a",
      }}
      spin
    />
  );

  return (

    <div className="admin-data-content" data-select2-id="15">
      <div className="row layout-top-spacing">
        <div className="col-xl-12 col-lg-12 col-md-12 col-12 layout-spacing">
          <div className="widget-content-area br-4" style={{ position: "relative" }}>
            {isLoading && (
              <div
                style={{
                  position: "absolute",
                  top: 0,
                  left: 0,
                  right: 0,
                  bottom: 0,
                  backgroundColor: "rgba(255,255,255,0.7)",
                  display: "flex",
                  justifyContent: "center",
                  alignItems: "center",
                  zIndex: 10,
                  flexDirection: "column",
                }}
              >
                <Spin
                  indicator={antIcon}
                  tip="Cargando datos, por favor espere..."
                  size="large"
                />
              </div>
            )}
            <div className="widget-content-area br-4">
              <div className="widget-one">
                <div className="row">
                  <div
                    className="col-lg-12 layout-spacing"
                    id="flFormsGrid"
                  >
                    <div className="statbox widget box box-shadow" style={{ position: 'relative', overflow: 'hidden' }}>
                      <div className="widget-header">
                        <div className="widget-content widget-content-area" >

                          <Formik
                            enableReinitialize
                            initialValues={{
                              ...formValues
                            }}
                            validationSchema={validationSchema}
                            onSubmit={handleSubmit}
                          >

                            {({ setFieldValue, values, isSubmitting }) => {
                              React.useEffect(() => {
                                setFieldValue('lenteContacto', lenteContacto);
                              }, [lenteContacto, setFieldValue]);
                              React.useEffect(() => {
                                setFieldValue('tieneFactura', tieneFactura);
                              }, [tieneFactura, setFieldValue]);
                              return (
                                <Form
                                >
                                  {values.es_cortesia && (
                                    <div
                                      style={{
                                        position: 'absolute',
                                        top: '22px',
                                        right: '-48px',
                                        width: '180px',
                                        transform: 'rotate(45deg)',
                                        background: 'linear-gradient(135deg, #16a34a, #22c55e)',
                                        color: '#fff',
                                        textAlign: 'center',
                                        fontWeight: 800,
                                        fontSize: '14px',
                                        letterSpacing: '2px',
                                        padding: '6px 0',
                                        boxShadow: '0 3px 8px rgba(0,0,0,0.25)',
                                        zIndex: 20,
                                        pointerEvents: 'none',
                                      }}
                                    >
                                      GRATIS
                                    </div>
                                  )}
                                  <div className="form-row align-items-end" style={{ marginBottom: '1rem' }}>
                                    <div className="col-md-3">
                                      <Checkbox
                                        checked={!!values.es_cortesia}
                                        onChange={(e) => {
                                          setFieldValue('es_cortesia', e.target.checked);
                                          if (!e.target.checked) setFieldValue('id_orden_relacionada', null);
                                        }}
                                      >
                                        <b>Orden de cortesía</b>
                                      </Checkbox>
                                    </div>
                                    {values.es_cortesia && (
                                      <div className="col-md-6">
                                        <h4>Orden relacionada (opcional)</h4>
                                        <OrdenRelacionadaSelect
                                          value={values.id_orden_relacionada}
                                          excluirId={orderId}
                                          onChange={(v) => setFieldValue('id_orden_relacionada', v)}
                                        />
                                        <ErrorMessage
                                          name="id_orden_relacionada"
                                          component="div"
                                          style={{ color: "red", fontSize: "12px" }}
                                        />
                                      </div>
                                    )}
                                  </div>
                                  {(cotizacionRefrescada || loadingCotizacion) && (
                                    <CotizacionInterfuerzaResumen
                                      loading={loadingCotizacion}
                                      cotizacion={cotizacionInterfuerza}
                                      anticipos={anticiposCotizacion}
                                      montosAnticipos={montosAnticipos}
                                      onMontoAnticipoChange={handleMontoAnticipoChange}
                                      loadingAnticipos={loadingCotizacion}
                                    />
                                  )}
                                  <div className="form-row" style={{ marginBottom: "2rem" }}>
                                    <div
                                      className="col-md-4"
                                      style={{
                                        position: 'relative'
                                      }}
                                    >
                                      <div style={{
                                        position: "absolute",
                                        bottom: "10px",
                                        left: "0"
                                      }}>
                                        <Link
                                          to={selectedPaciente ? `/historia-paciente/${selectedPaciente}` : '#'}
                                          style={{
                                            pointerEvents: selectedPaciente ? 'auto' : 'none',
                                            opacity: selectedPaciente ? 1 : 0.5,
                                            cursor: selectedPaciente ? 'pointer' : 'not-allowed',
                                            display: 'block', // Make link block-level
                                            width: '100%', // Take full width of parent
                                            textAlign: 'center' // Center the button
                                          }}
                                        >
                                          <a className="btn btn-success">Ir a la Historia del paciente</a>
                                        </Link>
                                      </div>
                                    </div>

                                    <div className="col-md-2">
                                      <h4>
                                        Fecha de solicitud
                                      </h4>
                                      <p className="ml-5">
                                        <b>
                                          {fecha_solicitud ? moment(fecha_solicitud).format('DD/MM/YYYY') : ''}
                                        </b>
                                      </p>
                                    </div>

                                    <div className="col-md-2">
                                      <h4>Nro. Cotización{values.es_cortesia ? '' : '*'}</h4>
                                      <Field name="nro_cotizacion">
                                        {({ field }) => (
                                          <input
                                            {...field}
                                            type="text"
                                            placeholder="Ingrese el número de cotización"
                                            className="form-control"
                                            style={{
                                              fontWeight: "bold",
                                              marginBottom: "1rem",
                                              height: "40px",
                                              fontSize: "12px",
                                              paddingLeft: "8px",
                                              "::placeholder": {
                                                fontSize: "12px"
                                              }
                                            }}
                                          />
                                        )}
                                      </Field>
                                      <ErrorMessage
                                        name="nro_cotizacion"
                                        component="div"
                                        style={{ color: "red", fontSize: "12px" }}
                                      />
                                      <Button
                                        size="small"
                                        loading={loadingCotizacion}
                                        onClick={() => handleConsultarCotizacion(values.nro_cotizacion)}
                                      >
                                        Consultar nuevamente
                                      </Button>
                                    </div>

                                    {tieneFactura && (
                                      <div className="col-md-2">
                                        <h4>Nro. Factura*</h4>
                                        <Field name="nro_factura">
                                          {({ field }) => (
                                            <input
                                              {...field}
                                              type="text"
                                              placeholder="Ingrese el número de factura"
                                              disabled
                                              className="form-control"
                                              style={{
                                                fontWeight: "bold",
                                                marginBottom: "1rem",
                                                height: "40px",
                                                fontSize: "12px",
                                                paddingLeft: "8px",
                                              }}
                                            />
                                          )}
                                        </Field>
                                        <ErrorMessage
                                          name="nro_factura"
                                          component="div"
                                          style={{ color: "red", fontSize: "12px" }}
                                        />
                                      </div>
                                    )}

                                    <div class="col-md-2"  >
                                      <h4>Nro. pacienteOrden*</h4>
                                      <Input
                                        name="nro_orden_id"
                                        value={values.nro_orden_id}
                                        onChange={(e) => {
                                          const onlyNumbers = e.target.value.replace(/\D/g, "");
                                          setFieldValue("nro_orden_id", onlyNumbers);
                                        }}
                                        disabled
                                        placeholder="Ingrese el número de pacienteOrden"
                                        style={{
                                          color: "red",
                                          fontWeight: "bold",
                                          marginBottom: "1rem",
                                          height: '40px',
                                        }}
                                      />
                                      <ErrorMessage
                                        name="nro_orden_id"
                                        component="div"
                                        style={{ color: "red", fontSize: "12px" }}
                                      />
                                    </div>
                                    <ClientePacienteSelect
                                      options={pacientes_options_selecteds}
                                      cliente={selectedCliente}
                                      paciente={selectedPaciente}
                                      onClienteChange={(value) => handleClienteChange(value, setFieldValue)}
                                      onPacienteChange={(value) => handlePacienteChange(value, setFieldValue)}
                                    />


                                    <div className="form-group col-md-4" >
                                      <label htmlFor="sucursales">Sucursal*</label>
                                      <Select
                                        showSearch
                                        value={selectedSucursal}
                                        placeholder="Seleccione una sucursal"
                                        onChange={(value) => {
                                          setSelectedSucursal(value)
                                          setFieldValue('id_sucursal', value);
                                        }}
                                        filterOption={(input, option) => {
                                          const searchTerms = input.toLowerCase().split(' ');
                                          return searchTerms.every(term =>
                                            (option?.label ?? '').toLowerCase().includes(term)
                                          );
                                        }}
                                        options={sucursales_option_selects}
                                        style={{
                                          width: "100%",
                                          height: "48px",
                                          color: "black",
                                          fontWeight: "bold",
                                        }}
                                      />

                                      <ErrorMessage name="id_sucursal" component="div" className="text-danger" />
                                    </div>
                                    <div className="form-group col-md-2">
                                      <label htmlFor="cedula">
                                        Cedula
                                      </label>
                                      <Input
                                        className="form-control"
                                        name="cedula"
                                        type="text"
                                        value={cedula}
                                        style={{
                                          color: "red",
                                          fontWeight: "bold",
                                          marginBottom: "1rem",
                                          height: '48px'
                                        }}
                                        disabled
                                      />
                                    </div>
                                    <div className="form-group col-md-2">
                                      <label htmlFor="inputEmail4">
                                        Celular
                                      </label>
                                      <Input
                                        className="form-control"
                                        name="telefono"
                                        type="text"
                                        value={telefono}
                                        style={{
                                          color: "red",
                                          fontWeight: "bold",
                                          marginBottom: "1rem",
                                          height: '48px'
                                        }}
                                        disabled
                                      />
                                    </div>
                                  </div>
                                  <div
                                    className="form-row"
                                    style={{
                                      marginTop: '-30px'
                                    }}
                                  >
                                    <div className="form-group col-md-12">
                                      <div className="table-responsive">
                                        {esOneFit ? (
                                          <table className="table table-bordered">
                                            <thead>
                                              <tr style={{ backgroundColor: '#4361ee' }}>
                                                <th className="text-center" style={{ color: 'white!important' }}>RX</th>
                                                <th style={{ color: 'white!important' }}>Poder</th>
                                                <th style={{ color: 'white!important' }}>DIA</th>
                                                <th style={{ color: 'white!important' }}>Edge</th>
                                                <th style={{ color: 'white!important' }}>PFSD</th>
                                                <th style={{ color: 'white!important' }}>CB</th>
                                                <th style={{ color: 'white!important' }}>CT</th>
                                              </tr>
                                            </thead>
                                            <tbody>
                                              <tr>
                                                <td className="text-center">OD</td>
                                                <td><input className="form-control" value={oneFitValues.poder_od} onChange={handleOneFitChange('poder_od')} /></td>
                                                <td><input className="form-control" value={oneFitValues.dia_od} onChange={handleOneFitChange('dia_od')} /></td>
                                                <td><input className="form-control" value={oneFitValues.edge_od} onChange={handleOneFitChange('edge_od')} /></td>
                                                <td><input className="form-control" value={oneFitValues.pfsd_od} onChange={handleOneFitChange('pfsd_od')} /></td>
                                                <td><input className="form-control" value={oneFitValues.cb_od} onChange={handleOneFitChange('cb_od')} /></td>
                                                <td><input className="form-control" value={oneFitValues.ct_od} onChange={handleOneFitChange('ct_od')} /></td>
                                              </tr>
                                              <tr>
                                                <td className="text-center">OI</td>
                                                <td><input className="form-control" value={oneFitValues.poder_oi} onChange={handleOneFitChange('poder_oi')} /></td>
                                                <td><input className="form-control" value={oneFitValues.dia_oi} onChange={handleOneFitChange('dia_oi')} /></td>
                                                <td><input className="form-control" value={oneFitValues.edge_oi} onChange={handleOneFitChange('edge_oi')} /></td>
                                                <td><input className="form-control" value={oneFitValues.pfsd_oi} onChange={handleOneFitChange('pfsd_oi')} /></td>
                                                <td><input className="form-control" value={oneFitValues.cb_oi} onChange={handleOneFitChange('cb_oi')} /></td>
                                                <td><input className="form-control" value={oneFitValues.ct_oi} onChange={handleOneFitChange('ct_oi')} /></td>
                                              </tr>
                                            </tbody>
                                          </table>
                                        ) : esOneFitMed ? (
                                          <table className="table table-bordered">
                                            <thead>
                                              <tr style={{ backgroundColor: '#4361ee' }}>
                                                <th className="text-center" style={{ color: 'white!important' }}>RX</th>
                                                <th style={{ color: 'white!important' }}>SAG</th>
                                                <th style={{ color: 'white!important' }}>Poder</th>
                                                <th style={{ color: 'white!important' }}>DIA</th>
                                                <th style={{ color: 'white!important' }}>MID</th>
                                                <th style={{ color: 'white!important' }}>LIM</th>
                                                <th style={{ color: 'white!important' }}>PFSD</th>
                                                <th style={{ color: 'white!important' }}>EDG</th>
                                                <th style={{ color: 'white!important' }}>CT</th>
                                              </tr>
                                            </thead>
                                            <tbody>
                                              <tr>
                                                <td className="text-center">OD</td>
                                                <td><input className="form-control" value={oneFitMedValues.sag_od} onChange={handleOneFitMedChange('sag_od')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.poder_od} onChange={handleOneFitMedChange('poder_od')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.dia_od} onChange={handleOneFitMedChange('dia_od')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.mid_od} onChange={handleOneFitMedChange('mid_od')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.lim_od} onChange={handleOneFitMedChange('lim_od')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.pfsd_od} onChange={handleOneFitMedChange('pfsd_od')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.edg_od} onChange={handleOneFitMedChange('edg_od')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.ct_od} onChange={handleOneFitMedChange('ct_od')} /></td>
                                              </tr>
                                              <tr>
                                                <td className="text-center">OI</td>
                                                <td><input className="form-control" value={oneFitMedValues.sag_oi} onChange={handleOneFitMedChange('sag_oi')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.poder_oi} onChange={handleOneFitMedChange('poder_oi')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.dia_oi} onChange={handleOneFitMedChange('dia_oi')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.mid_oi} onChange={handleOneFitMedChange('mid_oi')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.lim_oi} onChange={handleOneFitMedChange('lim_oi')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.pfsd_oi} onChange={handleOneFitMedChange('pfsd_oi')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.edg_oi} onChange={handleOneFitMedChange('edg_oi')} /></td>
                                                <td><input className="form-control" value={oneFitMedValues.ct_oi} onChange={handleOneFitMedChange('ct_oi')} /></td>
                                              </tr>
                                            </tbody>
                                          </table>
                                        ) : (
                                          <table className="table table-bordered">
                                            <thead>
                                              <tr
                                                style={{
                                                  backgroundColor: '#4361ee'
                                                }}
                                              >
                                                <th
                                                  className="text-center"
                                                  style={{
                                                    color: 'white!important'
                                                  }}
                                                >
                                                  RX
                                                </th>
                                                <th
                                                  className="text-center"
                                                  style={{
                                                    color: 'white!important',
                                                    width: "130px"
                                                  }}
                                                >
                                                  Esfera
                                                </th>
                                                <th
                                                  style={{
                                                    color: 'white!important',
                                                    width: "130px"
                                                  }}
                                                >
                                                  Cilindro
                                                </th>
                                                <th
                                                  style={{
                                                    color: 'white!important',
                                                    width: "130px"
                                                  }}
                                                >
                                                  Eje
                                                </th>
                                                <th
                                                  style={{
                                                    color: 'white!important',
                                                    width: "130px"
                                                  }}
                                                >
                                                  ADD
                                                </th>
                                                <th
                                                  style={{
                                                    color: 'white!important',
                                                  }}
                                                >
                                                  {esAro ? 'PRISMA' : 'Tipo de lente de contacto'}
                                                </th>
                                                <th
                                                  style={{
                                                    color: 'white!important',
                                                    width: "130px"
                                                  }}
                                                >
                                                  {esAro ? 'DISTANCIA PUPILAR' : 'Curva Base'}
                                                </th>
                                                <th
                                                  style={{
                                                    color: 'white!important',
                                                    width: "130px"
                                                  }}
                                                >
                                                  {esAro ? 'ALTURA' : 'Diametro'}
                                                </th>
                                              </tr>
                                            </thead>
                                            <tbody>
                                              <tr>
                                                <td className="text-center">
                                                  OD
                                                </td>
                                                <td>
                                                  <Field
                                                    className="form-control"
                                                    name="esfera_od"
                                                    as="input"
                                                    style={{
                                                      width: esAro ? '90px' : '120px',
                                                    }}
                                                  />
                                                </td>
                                                <td>
                                                  <Field
                                                    className="form-control"
                                                    name="cilindro_od"

                                                    as="input"
                                                  />
                                                </td>
                                                <td>
                                                  <Field
                                                    className="form-control"
                                                    name="eje_od"

                                                    as="input"
                                                  />
                                                </td>
                                                <td>
                                                  <Field
                                                    className="form-control"
                                                    name="add_od"

                                                    as="input"
                                                  />
                                                </td>
                                                <td>
                                                  <Field
                                                    className="form-control"
                                                    placeholder="△"
                                                    type="text"
                                                    name="prisma_od"
                                                    as="input"
                                                  />
                                                </td>
                                                <td >
                                                  <Field
                                                    className="form-control"
                                                    name="distancia_od"
                                                    as="input"
                                                  />
                                                </td>
                                                <td>
                                                  <Field
                                                    className="form-control"
                                                    name="altura_od"
                                                    as="input"
                                                  />
                                                </td>
                                              </tr>
                                              <tr>
                                                <td className="text-center">
                                                  OI
                                                </td>
                                                <td>
                                                  <Field
                                                    className="form-control"
                                                    name="esfera_oi"
                                                    as="input"
                                                    style={{
                                                      width: esAro ? '90px' : '120px',
                                                    }}
                                                  />
                                                </td>
                                                <td>
                                                  <Field
                                                    className="form-control"
                                                    name="cilindro_oi"

                                                    as="input"
                                                  />
                                                </td>
                                                <td>
                                                  <Field
                                                    className="form-control"
                                                    name="eje_oi"

                                                    as="input"
                                                  />
                                                </td>
                                                <td>
                                                  <Field
                                                    className="form-control"
                                                    name="add_oi"

                                                    as="input"
                                                  />
                                                </td>
                                                <td>
                                                  <Field
                                                    className="form-control"
                                                    type="text"
                                                    // placeholder="△"
                                                    name="prisma_oi"
                                                    as="input"
                                                  />
                                                </td>
                                                {esAro ? (
                                                  <td></td>
                                                ) : (
                                                  <td>
                                                    <Field
                                                      className="form-control"
                                                      type="text"
                                                      name="distancia_oi"
                                                      as="input"
                                                    />
                                                  </td>
                                                )}
                                                <td>
                                                  <Field
                                                    className="form-control"
                                                    name="altura_oi"

                                                    as="input"
                                                  />
                                                </td>
                                              </tr>
                                            </tbody>
                                          </table>
                                        )}
                                      </div>
                                    </div>
                                  </div>

                                  {
                                    esAro && (
                                      <div
                                        style={{
                                          border: '2px solid blue',
                                          borderRadius: '25px',
                                          marginTop: '-20px',
                                          padding: '15px'
                                          // background: 'red'
                                        }}
                                      >
                                        <Row gutter={[16, 16]}>
                                          <Col xxl={24} xl={24} md={24}>
                                            <div
                                              style={{
                                                fontSize: '20px',
                                                color: 'black'
                                              }}
                                            >
                                              Caracteristicas de Cristales
                                              <span style={{ fontSize: '13px', color: 'gray', marginLeft: '10px' }}>
                                                <b>(Click al ojo para cambiar de derecho a izquierdo)</b>
                                                <EyeOutlined style={{
                                                  cursor: 'pointer',
                                                  color: isLeftEye ? 'blue' : '#067231',
                                                  marginLeft: '10px'
                                                }} />
                                              </span>
                                            </div>
                                          </Col>
                                          <Col xxl={8} xl={8} md={8}>
                                            <h6
                                              className="text-center p-2"
                                              onClick={toggleEye}
                                              style={{
                                                cursor: 'pointer',
                                                color: isLeftEye ? 'blue' : '#067231',
                                              }}
                                            >
                                              {isLeftEye ? <EyeOutlined style={{ marginRight: '8px' }} /> : null}
                                              TIPO DE CRISTAL {isLeftEye ? "OJO IZQUIERDO" : "OJO DERECHO"}
                                              {!isLeftEye ? <EyeOutlined style={{ marginLeft: '8px' }} /> : null}
                                            </h6>

                                            <Select
                                              showSearch
                                              value={null}
                                              style={{
                                                width: '100%', color: 'transparent',
                                                background: 'white !important'
                                              }}
                                              optionFilterProp="label"
                                              onChange={handleSelectChange}

                                              options={cristales_options_selecteds.map(servicio => ({
                                                value: servicio.value,
                                                label: servicio.label
                                              }))}
                                            >
                                            </Select>
                                            <div
                                              style={{
                                                // display: 'ruby',
                                                marginTop: '10px',
                                                marginBottom: '10px'
                                              }}
                                              onClick={() => {
                                              }}
                                            >
                                              {
                                                serviciosRealizados.map((servicio, index) => {
                                                  return (
                                                    <>
                                                      <div
                                                        style={index !== 0 ? { marginTop: '10px', color: 'black' } : { color: 'black' }}
                                                      >
                                                        {servicio.ojo ? servicio.ojo : ""}  {servicio.servicio ? servicio.servicio : ""} :
                                                        {/* {
                                                  index == 0
                                                    ? "Ojo Derecho:"
                                                    : "Ojo Izquierdo:"
                                                } */}

                                                      </div>
                                                      <div
                                                        style={{
                                                          color: 'black',
                                                          background: 'white',
                                                          border: '1px solid gray',
                                                          paddingTop: '5px',
                                                          paddingBottom: '5px',
                                                          paddingLeft: '10px',
                                                          paddingRight: '10px',
                                                          borderRadius: '20px',
                                                          // display: 'flex',
                                                          display: 'table-cell',
                                                          marginRight: '5px',
                                                          marginTop: '5px'
                                                        }}
                                                      >
                                                        {servicio.label}
                                                        <span
                                                          style={{
                                                            marginLeft: '5px',
                                                            cursor: 'pointer'
                                                          }}
                                                          onClick={() => {
                                                            setServiciosRealizados(prev => {
                                                              const restante = prev.filter(serv => serv.ojo !== servicio.ojo);
                                                              const siguesMultifocal = restante.some(s => s.label.toLowerCase().includes("multifocal"));
                                                              if (!siguesMultifocal) setTipoCorredor('');
                                                              return restante;
                                                            });
                                                          }}
                                                        >
                                                          <CloseCircleTwoTone twoToneColor="#eb2f96" />
                                                        </span>
                                                      </div>
                                                    </>
                                                  )
                                                })
                                              }

                                            </div>
                                            {(tipoCorredor || tipoCristalMultifocal()) && (
                                              <>
                                                <div
                                                  style={{ marginTop: '10px', color: 'black' }}
                                                >
                                                  Tipo Corredor
                                                </div>
                                                <Select
                                                  showSearch
                                                  value={tipoCorredor}
                                                  style={{
                                                    width: '100%', color: 'transparent',
                                                    background: 'white !important'
                                                  }}
                                                  optionFilterProp="label"
                                                  onChange={(value, option) => setTipoCorredor(option.label)}
                                                  options={[
                                                    { value: "corredor-corto", label: "Corredor Corto" },
                                                    { value: "corredor-largo", label: "Corredor Largo" },
                                                  ]}
                                                >
                                                </Select>
                                              </>
                                            )}
                                          </Col>
                                          <Col xxl={8} xl={8} md={8}>
                                            <h6
                                              className="text-center p-2"
                                              onClick={toggleEyeMaterial}
                                              style={{
                                                cursor: 'pointer',
                                                color: isLeftEyeMaterial ? 'blue' : '#067231',
                                              }}
                                            >
                                              {isLeftEyeMaterial ? <EyeOutlined style={{ marginRight: '8px' }} /> : null}
                                              MATERIAL {isLeftEyeMaterial ? "OJO IZQUIERDO" : "OJO DERECHO"}
                                              {!isLeftEyeMaterial ? <EyeOutlined style={{ marginLeft: '8px' }} /> : null}
                                            </h6>

                                            <Select
                                              showSearch
                                              value={null}
                                              style={{
                                                width: '100%', color: 'transparent',
                                                background: 'white !important'
                                              }}
                                              optionFilterProp="label"
                                              onChange={handleSelectChangeMaterial}
                                              options={materiales_options_selecteds.map(servicio => ({
                                                value: servicio.value,
                                                label: servicio.label
                                              }))}
                                            >
                                            </Select>
                                            <div
                                              style={{
                                                // display: 'ruby',
                                                marginTop: '10px',
                                                marginBottom: '10px'
                                              }}
                                              onClick={() => {
                                              }}
                                            >
                                              {
                                                materialesSeleccionados.map((servicio, index) => {
                                                  return (
                                                    <>
                                                      <div
                                                        style={index !== 0 ? { marginTop: '10px', color: 'black' } : { color: 'black' }}
                                                      >
                                                        {servicio.ojo ? servicio.ojo : ""}  {servicio.servicio ? servicio.servicio : ""} :
                                                        {/* {
                                                  index == 0
                                                    ? "Ojo Derecho:"
                                                    : "Ojo Izquierdo:"
                                                } */}

                                                      </div>
                                                      <div
                                                        style={{
                                                          color: 'black',
                                                          background: 'white',
                                                          border: '1px solid gray',
                                                          paddingTop: '5px',
                                                          paddingBottom: '5px',
                                                          paddingLeft: '10px',
                                                          paddingRight: '10px',
                                                          borderRadius: '20px',
                                                          // display: 'flex',
                                                          display: 'table-cell',
                                                          marginRight: '5px',
                                                          marginTop: '5px'
                                                        }}
                                                      >
                                                        {servicio.label}
                                                        <span
                                                          style={{
                                                            marginLeft: '5px',
                                                            cursor: 'pointer'
                                                          }}
                                                          onClick={() => {
                                                            setMaterialesSeleccionados(prev => prev.filter(mat => mat.ojo !== servicio.ojo));
                                                          }}
                                                        >
                                                          <CloseCircleTwoTone twoToneColor="#eb2f96" />
                                                        </span>
                                                      </div>
                                                    </>
                                                  )
                                                })
                                              }

                                            </div>
                                          </Col>
                                          <Col xxl={8} xl={8} md={8}>
                                            <h6
                                              className="text-center p-2"
                                              onClick={toggleEyeTratamientos}
                                              style={{
                                                cursor: 'pointer',
                                                color: isLeftEyeTratamientos ? 'blue' : '#067231',
                                              }}
                                            >
                                              {isLeftEyeTratamientos ? <EyeOutlined style={{ marginRight: '8px' }} /> : null}
                                              TRATAMIENTOS Y FILTROS {isLeftEyeTratamientos ? "OJO IZQUIERDO" : "OJO DERECHO"}
                                              {!isLeftEyeTratamientos ? <EyeOutlined style={{ marginLeft: '8px' }} /> : null}
                                            </h6>
                                            <Select
                                              showSearch
                                              value={null}
                                              style={{
                                                width: '100%', color: 'transparent',
                                                background: 'white !important'
                                              }}
                                              optionFilterProp="label"
                                              onChange={handleSelectChangeTratamientos}
                                              options={tratamientos_options_selecteds.map(servicio => ({
                                                value: servicio.value,
                                                label: servicio.label
                                              }))}
                                            >
                                            </Select>
                                            <div
                                              style={{
                                                // display: 'ruby',
                                                marginTop: '10px',
                                                marginBottom: '10px'
                                              }}
                                              onClick={() => {
                                              }}
                                            >
                                              {
                                                tratamientosFiltros.map((servicio, index) => {
                                                  return (
                                                    <>
                                                      <div
                                                        style={index !== 0 ? { marginTop: '10px', color: 'black' } : { color: 'black' }}
                                                      >
                                                        {servicio.ojo ? servicio.ojo : ""}  {servicio.servicio ? servicio.servicio : ""} :
                                                        {/* {
                                                  index == 0
                                                    ? "Ojo Derecho:"
                                                    : "Ojo Izquierdo:"
                                                } */}

                                                      </div>
                                                      <div
                                                        style={{
                                                          color: 'black',
                                                          background: 'white',
                                                          border: '1px solid gray',
                                                          paddingTop: '5px',
                                                          paddingBottom: '5px',
                                                          paddingLeft: '10px',
                                                          paddingRight: '10px',
                                                          borderRadius: '20px',
                                                          // display: 'flex',
                                                          display: 'table-cell',
                                                          marginRight: '5px',
                                                          marginTop: '5px'
                                                        }}
                                                      >
                                                        {servicio.label}
                                                        <span
                                                          style={{
                                                            marginLeft: '5px',
                                                            cursor: 'pointer'
                                                          }}
                                                          onClick={() => {
                                                            setTratamientosFiltros(prev => prev.filter(trat => trat.ojo !== servicio.ojo));
                                                          }}
                                                        >
                                                          <CloseCircleTwoTone twoToneColor="#eb2f96" />
                                                        </span>
                                                      </div>
                                                    </>
                                                  )
                                                })
                                              }

                                            </div>
                                          </Col>
                                        </Row>

                                      </div>
                                    )
                                  }
                                  <div
                                    style={{
                                      border: '2px solid blue',
                                      borderRadius: '25px',
                                      marginTop: '10px',
                                      padding: '10px 50px'
                                    }}
                                  >
                                    <Row
                                      gutter={[16, 16]}
                                    >
                                      <Col
                                        xxl={14} xl={14} md={14}
                                        style={{
                                          // alignContent: 'center'
                                        }}
                                      >
                                        <Row
                                          gutter={[16, 16]}
                                        >
                                          <Col xxl={24} xl={24} md={24}>
                                            <div
                                              style={{
                                                fontSize: '20px',
                                                color: 'black',
                                                marginTop: '40px'
                                              }}
                                            >
                                              Caracteristicas de Aro
                                            </div>
                                          </Col>
                                          {esAro && (
                                            <Col xxl={5} xl={5} md={5}>
                                              <div>
                                                <label className="new-control new-radio radio-classic-primary">
                                                  <b>ARO CENTEVI</b>
                                                  <Field
                                                    className="new-control-input"
                                                    checked={aroCentevi}
                                                    type="radio"
                                                    name="aro_centevi"
                                                    onChange={() => {
                                                      setAroCentevi(true)
                                                    }
                                                    }
                                                  />
                                                  <span className="new-control-indicator" />
                                                </label>
                                              </div>
                                            </Col>
                                          )}
                                          {esAro && (
                                            <Col xxl={5} xl={5} md={5}>
                                              <div>
                                                <label className="new-control new-radio radio-classic-primary">
                                                  <b>ARO PROPIO</b>
                                                  <Field
                                                    className="new-control-input"
                                                    checked={!aroCentevi}
                                                    type="radio"
                                                    onChange={() => setAroCentevi(false)}
                                                  />
                                                  <span className="new-control-indicator" />
                                                </label>
                                              </div>
                                            </Col>
                                          )}
                                          {esAro && (
                                            <Col xxl={5} xl={5} md={5}>
                                              <div
                                                style={{
                                                  // display: 'flex'
                                                }}
                                              >
                                                <div style={{ marginTop: '-15px' }}>
                                                  <b>CÓDIGO</b>
                                                </div>
                                                <Field
                                                  className="form-control"
                                                  name="codigo"
                                                  style={{
                                                    marginLeft: '0px', height: '30px',
                                                    width: '100%'
                                                  }}
                                                  as="input"
                                                  disabled={!aroCentevi}
                                                />
                                              </div>
                                            </Col>
                                          )}

                                          <Col xxl={esAro ? 9 : 12} xl={esAro ? 9 : 12} md={esAro ? 9 : 12}>
                                            {esAro && (
                                              <div
                                                style={{
                                                  // display: 'flex'
                                                }}
                                              >
                                                <div style={{ marginTop: '-68px' }}>
                                                  <b>COLOR*</b>
                                                </div>
                                                <Field
                                                  className="form-control"
                                                  name="color"
                                                  style={{
                                                    marginLeft: '0px', height: '30px'
                                                  }}
                                                />
                                              </div>
                                            )}

                                            <div style={{}}>
                                              <div style={{ marginTop: '1px' }}>
                                                <b>MARCA</b>
                                              </div>
                                              {esAro ? (

                                                <Field
                                                  className="form-control"
                                                  name="marca"
                                                  style={{ marginLeft: '0px', height: '30px', display: 'block' }}
                                                />
                                              ) : (
                                                <div style={{ display: 'flex', gap: '10px' }}>
                                                  <div style={{ flex: 1 }}>
                                                    <div style={{ marginBottom: '5px', fontSize: '12px' }}>Ojo Derecho</div>
                                                    <Select
                                                      name="marca"
                                                      value={selectedMarca}
                                                      placeholder="Selecciona la marca"
                                                      showSearch
                                                      style={{
                                                        width: "100%",
                                                        height: "48px",
                                                        color: "black",
                                                        fontWeight: "bold",
                                                      }}
                                                      onChange={(value) => {
                                                        setSelectedMarca(value);
                                                        setFieldValue("marca", value);
                                                      }}
                                                      filterOption={(input, option) =>
                                                        option.label.toLowerCase().includes(input.toLowerCase())
                                                      }
                                                      options={marcasOptions.map(marca => ({
                                                        value: marca.label,
                                                        label: marca.label,
                                                      }))}
                                                    />
                                                    <ErrorMessage name="marca" component="div" className="text-danger" />
                                                  </div>

                                                  <div style={{ flex: 1 }}>
                                                    <div style={{ marginBottom: '5px', fontSize: '12px' }}>Ojo Izquierdo</div>
                                                    <Select
                                                      name="marca_oi"
                                                      value={selectedMarcaOI}
                                                      placeholder="Selecciona la marca"
                                                      showSearch
                                                      style={{
                                                        width: "100%",
                                                        height: "48px",
                                                        color: "black",
                                                        fontWeight: "bold",
                                                      }}
                                                      onChange={(value) => {
                                                        setSelectedMarcaOI(value);
                                                        setFieldValue("marca_oi", value);
                                                      }}
                                                      filterOption={(input, option) =>
                                                        option.label.toLowerCase().includes(input.toLowerCase())
                                                      }
                                                      options={marcasOptions.map(marca => ({
                                                        value: marca.label,
                                                        label: marca.label,
                                                      }))}
                                                    />
                                                    <ErrorMessage name="marca_oi" component="div" className="text-danger" />
                                                  </div>
                                                </div>
                                              )}
                                            </div>
                                          </Col>

                                          <Col xxl={24} xl={24} md={24}>
                                            <Row
                                              gutter={[16, 16]}
                                            >
                                              <Col xxl={12} xl={12} md={12}>
                                                <Row>

                                                  {esAro && (
                                                    <Col xxl={24} xl={24} md={24}>
                                                      <div
                                                        style={{
                                                          // display: 'flex'
                                                          marginBottom: '10px'
                                                        }}
                                                      >

                                                        <b>TIPO DE ARO*:</b>
                                                        <Select
                                                          showSearch
                                                          placeholder="Selecciona el tipo de aro"
                                                          value={tipoAro}
                                                          options={tipo_aro_options_selecteds}
                                                          style={{
                                                            width: "100%",
                                                            height: "40px",
                                                            color: "black",
                                                            fontWeight: "bold",
                                                          }}
                                                          onChange={(value) => {
                                                            const selectedOption = tipo_aro_options_selecteds.find(option => option.value === value);
                                                            if (selectedOption) {
                                                              setTipoAro(selectedOption.label);
                                                              setFieldValue("tipo_aro", selectedOption.label);
                                                            }
                                                          }}
                                                          filterOption={(input, option) =>
                                                            option.label.toLowerCase().includes(input.toLowerCase())
                                                          }
                                                        />
                                                        <ErrorMessage name="tipo_aro" component="div" className="text-danger" />
                                                      </div>
                                                    </Col>
                                                  )}


                                                  <Col xxl={24} xl={24} md={24}>
                                                    <div
                                                    >
                                                      <b>DOCTOR*:</b>
                                                      <Select
                                                        showSearch
                                                        placeholder="Seleccione el doctor"
                                                        value={doctorSeleccionado}
                                                        options={usuarios_doctores_options_selecteds}
                                                        style={{
                                                          width: "100%",
                                                          height: "48px",
                                                          color: "black",
                                                          fontWeight: "bold",
                                                        }}
                                                        onChange={(value) => {
                                                          const selectedOption = usuarios_doctores_options_selecteds.find(option => option.value === value);
                                                          if (selectedOption) {
                                                            setDoctorSeleccionado(selectedOption.label);
                                                            setFieldValue("doctor", selectedOption.label)
                                                          }
                                                        }}
                                                      />
                                                      <ErrorMessage name="doctor" component="div" className="text-danger" />
                                                    </div>
                                                  </Col>

                                                  <Col xxl={24} xl={24} md={24}>
                                                    <div
                                                      style={{
                                                        marginTop: '10px'
                                                      }}
                                                    >
                                                      <b>ELABORADO POR</b>
                                                      <Input
                                                        value={pacienteOrden?.elaborado_por}
                                                        disabled />
                                                    </div>
                                                  </Col>
                                                </Row>
                                              </Col>

                                              <Col xxl={12} xl={12} md={12}>
                                                <b>OBSERVACIONES</b>
                                                <Field
                                                  as={TextArea}
                                                  className="form-control"
                                                  name='observaciones'
                                                  style={{
                                                    height: '180px'
                                                  }}
                                                  rows="5"
                                                />
                                              </Col>
                                            </Row>
                                          </Col>
                                        </Row>
                                      </Col>

                                      {esAro && (
                                        <Col
                                          xxl={10} xl={10} md={10}
                                          style={{
                                            alignContent: "center",
                                            position: 'relative'
                                          }}
                                        >
                                          <div
                                            style={{
                                              width: '470px',
                                              height: '470px',
                                              // alignContent: "center",
                                            }}
                                          >
                                            <img
                                              src="/assets/img/recetas/lentessinbarilla.png"
                                              style={{
                                                width: "120%",
                                                // height: "80px"
                                              }}
                                            />
                                            <div
                                              style={{
                                                position: 'absolute',
                                                top: '208px',
                                                width: '70px',
                                                border: '1px solid red',
                                                left: '29px'
                                              }}
                                            >
                                              <Field
                                                name='l_uno'
                                                style={{
                                                  width: '68px'
                                                }}
                                              />
                                            </div>


                                            <div
                                              style={{
                                                position: 'absolute',
                                                top: '128px',
                                                width: '70px',
                                                border: '1px solid red',
                                                left: '147px'
                                              }}
                                            >
                                              <Field
                                                name='l_dos'
                                                style={{
                                                  width: '68px'
                                                }}
                                              />
                                            </div>

                                            <div
                                              style={{
                                                position: 'absolute',
                                                top: '169px',
                                                width: '70px',
                                                border: '1px solid red',
                                                left: '261px'
                                              }}
                                            >
                                              <Field
                                                name='l_tres'
                                                style={{
                                                  width: '68px'
                                                }}
                                              />
                                            </div>

                                            <div
                                              style={{
                                                position: 'absolute',
                                                top: '288px',
                                                width: '70px',
                                                border: '1px solid red',
                                                left: '155px'
                                              }}
                                            >
                                              <Field
                                                name='l_cuatro'
                                                style={{
                                                  width: '68px'
                                                }}
                                              />
                                            </div>

                                            <div
                                              style={{
                                                position: 'absolute',
                                                top: '205px',
                                                width: '70px',
                                                border: '1px solid red',
                                                left: '374px'
                                              }}
                                            >
                                              <Field
                                                name='l_cinco'
                                                style={{
                                                  width: '68px'
                                                }}
                                              />
                                            </div>

                                          </div>


                                        </Col>
                                      )}
                                    </Row>
                                  </div>
                                  <button
                                    className="btn btn-success mt-3"
                                    type="submit"
                                    disabled={loadingCotizacion}
                                  >
                                    Editar Receta
                                  </button>
                                </Form>
                              )
                            }}
                          </Formik>
                        </div>
                      </div>
                    </div>

                  </div>
                </div>
              </div>
            </div>
          </div>
        </div>
      </div>
    </div>
  )
}

export default EditOrden