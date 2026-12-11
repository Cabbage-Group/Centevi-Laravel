// redux/slices/pacientesSlice.js
import { createSlice, createAsyncThunk } from "@reduxjs/toolkit";
import axios from "axios";
import API from "../../../config/config.js";

export const fetchPacientes = createAsyncThunk(
  "pacientes/fetchPacientes",
  async ({
    page = 1,
    limit = 50000,
    sortOrder = "desc",
    sortColumn = "fecha_creacion",
    search = "",
    doctor = null,
    obtenerBloques = 0,
    tipo_registro = ""
  }) => {
    const params = { page, limit, sortOrder, sortColumn, search, obtenerBloques };
    if (doctor) params.doctor = doctor;
    if (tipo_registro) params.tipo_registro = tipo_registro;
    const response = await axios.get(`${API}/pacientes`, { params });
    return response.data;
  }
);

export const fetchPacientesMenciones = createAsyncThunk(
  "pacientes/fetchPacientesMenciones",
  async ({ search = "" }) => {
    const response = await axios.get(`${API}/menciones/pacientes`, {
      params: { search },
    });
    return response.data;
  }
);

export const eliminarPaciente = createAsyncThunk(
  "pacientes/eliminarPaciente",
  async (id_paciente) => {
    const response = await axios.delete(`${API}/pacientes/${id_paciente}`);
    return response.data;
  }
);

export const fetchInterfuerza = createAsyncThunk(
  "pacientes/fetchInterfuerza",
  async ({ ruc, usuario, id_paciente }, { rejectWithValue }) => {
    try {
      const response = await axios.post(`${API}/verificar-interfuerza`, { ruc, usuario, id_paciente });
      return response.data;
    } catch (error) {
      if (error.response) {
        return rejectWithValue(error.response.data);
      } else {
        return rejectWithValue({ message: "Error desconocido" });
      }
    }
  }
);

export const fetchMentionUsers = createAsyncThunk("mentions/fetchMentionUsers", async (search) => {
  const response = await axios.get(`${API}/menciones/pacientes`, {
    params: { search },
  });
  return response.data.data;
});

export const fetchPacientesTiempoSinConsultas = createAsyncThunk(
  "pacientes/fetchPacientesTiempoSinConsultas",
  async (id) => {
    const response = await axios.get(`${API}/pacientes/${id}/tiempo-sin-consulta`);
    return response.data;
  }
);

export const fetchPacienteByCodigoInterfuerza = createAsyncThunk(
  "pacientes/fetchPacienteByCodigoInterfuerza",
  async (codigoInterfuerza, { rejectWithValue }) => {
    try {
      const response = await axios.get(`${API}/pacientes`, {
        params: { codigo_interfuerza: codigoInterfuerza, limit: 1 },
      });
      return response.data;
    } catch (error) {
      if (error.response) {
        return rejectWithValue(error.response.data);
      }
      return rejectWithValue({ message: "Error desconocido" });
    }
  }
);

const pacientesSlice = createSlice({
  name: "pacientes",
  initialState: {
    data: [],
    pacientes: [],
    pacientes_options_selecteds: [],
    pacientes_options_agenda: [],
    pacientes_menciones: [],
    pacientes_options_cotizacion: [],
    users: [],
    pacientes_consultas_tiempo: "",
    meta: {},
    status: "idle",
    statusInterfuerza: "idle",
    errorInterfaz: null,
    error: null,
    search: "",
    doctor: "",
    paciente_por_cotizacion: null,
    status_paciente_por_cotizacion: "idle",
  },
  reducers: {},
  extraReducers: (builder) => {
    builder
      .addCase(fetchPacientes.pending, (state) => {
        state.status = "loading";
        state.pacientes = [];
        state.meta = {};
      })
      .addCase(fetchPacientes.fulfilled, (state, action) => {
        state.status = "succeeded";
        state.pacientes = action.payload.data;
        state.meta = action.payload.meta;

        state.pacientes_options_selecteds = action.payload.data.map(
          ({ id_paciente, nro_cedula, nombres, apellidos, ...rest }) =>
            id_paciente
              ? {
                value: id_paciente,
                label: `Numero Cedula: ${nro_cedula || 'S/C'} || Nombres: ${[nombres, apellidos].filter(Boolean).join(' ') || `#${id_paciente}`}`,
                nro_cedula,
                nombres,
                apellidos,
                ...rest,
              }
              : { ...rest }
        );
        state.pacientes_options_agenda = action.payload.data
          .filter(({ estado }) => estado !== 0)
          .map(({ id_paciente, nro_cedula, nombres, apellidos, ...rest }) =>
            id_paciente && nombres && apellidos && nro_cedula
              ? {
                id: id_paciente,
                label: `${nombres} ${apellidos}`,
                value: id_paciente,
                nro_cedula,
                nombres,
                apellidos,
                ...rest,
              }
              : null
          )
          .filter(Boolean)
          .filter((item, index, self) => index === self.findIndex((t) => t.label === item.label));
        state.pacientes_options_cotizacion = action.payload.data
          .filter(({ codigo }) => codigo !== null)
          .map(({ id_paciente, nro_cedula, nombres, apellidos, codigo, ...rest }) =>
            id_paciente && nombres && apellidos && nro_cedula
              ? {
                value: codigo,
                label: `Numero Cedula: ${nro_cedula} || Nombres: ${nombres} ${apellidos}`,
                ...rest,
              }
              : { ...rest }
          );
      })
      .addCase(fetchPacientes.rejected, (state, action) => {
        state.status = "failed";
        state.data = [];
        state.pacientes = [];
        state.pacientes_options_selecteds = [];
        state.error = action.error.message;
      })
      .addCase(eliminarPaciente.pending, (state) => {
        state.status = "loading";
      })
      .addCase(eliminarPaciente.fulfilled, (state, action) => {
        state.status = "succeeded";
        // Elimina el paciente del estado local
        state.pacientes = state.pacientes.filter((paciente) => paciente.id !== action.meta.arg);
      })
      .addCase(eliminarPaciente.rejected, (state, action) => {
        state.status = "failed";
        state.error = action.error.message;
        state.data = [];
        state.pacientes = [];
        state.pacientes_options_selecteds = [];
      })
      .addCase(fetchPacientesMenciones.fulfilled, (state, action) => {
        state.pacientes_menciones = action.payload.data;
      })
      .addCase(fetchInterfuerza.pending, (state) => {
        state.statusInterfuerza = "loading";
      })
      .addCase(fetchInterfuerza.fulfilled, (state, action) => {
        state.statusInterfuerza = "succeeded";
      })
      .addCase(fetchInterfuerza.rejected, (state, action) => {
        state.statusInterfuerza = "failed";
        state.errorInterfaz = action.error.message;
      })
      .addCase(fetchMentionUsers.pending, (state) => {
        state.loading = true;
        state.error = null;
      })
      .addCase(fetchMentionUsers.fulfilled, (state, action) => {
        state.loading = false;
        state.users = action.payload;
      })
      .addCase(fetchMentionUsers.rejected, (state, action) => {
        state.loading = false;
        state.error = action.error.message;
      })
      .addCase(fetchPacientesTiempoSinConsultas.pending, (state) => {
        state.loading = true;
        state.error = null;
      })
      .addCase(fetchPacientesTiempoSinConsultas.fulfilled, (state, action) => {
        console.log("Tiempo sin consultas:", action.payload);
        state.loading = false;
        state.pacientes_consultas_tiempo = action.payload.tiempo;
      })
      .addCase(fetchPacientesTiempoSinConsultas.rejected, (state, action) => {
        state.loading = false;
        state.error = action.error.message;
      })
      .addCase(fetchPacienteByCodigoInterfuerza.pending, (state) => {
        state.status_paciente_por_cotizacion = "loading";
      })
      .addCase(fetchPacienteByCodigoInterfuerza.fulfilled, (state, action) => {
        state.status_paciente_por_cotizacion = "succeeded";
        state.paciente_por_cotizacion = action.payload.data?.[0] || null;
      })
      .addCase(fetchPacienteByCodigoInterfuerza.rejected, (state, action) => {
        state.status_paciente_por_cotizacion = "failed";
        state.paciente_por_cotizacion = null;
      });
  },
});

export const { limpiarPacientePorCotizacion } = pacientesSlice.actions;

export default pacientesSlice.reducer;
