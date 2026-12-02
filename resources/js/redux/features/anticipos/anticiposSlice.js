// redux/features/anticipos/anticiposSlice.js
import { createAsyncThunk, createSlice } from '@reduxjs/toolkit';
import axios from 'axios';
import API from '../../../config/config';

export const fetchAnticipos = createAsyncThunk(
  'anticipos/fetchAnticipos',
  async (
    {
      page = 1,
      limit = 25,
      sortColumn = 'created_at',
      sortOrder = 'desc',
      searchTerm = '',
      id_paciente = '',
    } = {},
    { rejectWithValue }
  ) => {
    try {
      const response = await axios.get(`${API}/anticipos`, {
        params: {
          page,
          limit,
          sortColumn,
          sortOrder,
          searchTerm,
          id_paciente,
        },
      });

      return response.data;
    } catch (error) {
      return rejectWithValue(
        error.response?.data || {
          message: 'Error al cargar los anticipos',
        }
      );
    }
  }
);

export const fetchAnticipo = createAsyncThunk(
  'anticipos/fetchAnticipo',
  async (id, { rejectWithValue }) => {
    try {
      const response = await axios.get(`${API}/anticipos/${id}`);
      return response.data;
    } catch (error) {
      return rejectWithValue(
        error.response?.data || {
          message: 'Error al cargar el anticipo',
        }
      );
    }
  }
);

export const createAnticipo = createAsyncThunk(
  'anticipos/createAnticipo',
  async (data, { rejectWithValue }) => {
    try {
      const response = await axios.post(
        `${API}/anticipos`,
        data
      );

      return response.data;
    } catch (error) {
      return rejectWithValue(
        error.response?.data || {
          message: 'Error al crear el anticipo',
        }
      );
    }
  }
);

export const updateAnticipo = createAsyncThunk(
  'anticipos/updateAnticipo',
  async ({ id, data }, { rejectWithValue }) => {
    try {
      const response = await axios.put(
        `${API}/anticipos/${id}`,
        data
      );

      return response.data;
    } catch (error) {
      return rejectWithValue(
        error.response?.data || {
          message: 'Error al actualizar el anticipo',
        }
      );
    }
  }
);

export const deleteAnticipo = createAsyncThunk(
  'anticipos/deleteAnticipo',
  async (id, { rejectWithValue }) => {
    try {
      const response = await axios.delete(
        `${API}/anticipos/${id}`
      );

      return {
        ...response.data,
        id,
      };
    } catch (error) {
      return rejectWithValue(
        error.response?.data || {
          message: 'Error al eliminar el anticipo',
        }
      );
    }
  }
);

export const fetchAnticiposDisponibles = createAsyncThunk(
  'anticipos/fetchDisponibles',
  async (idPaciente, { rejectWithValue }) => {
    try {
      const response = await axios.get(
        `${API}/pacientes/${idPaciente}/anticipos-disponibles`
      );

      return response.data;
    } catch (error) {
      return rejectWithValue(
        error.response?.data || {
          message: 'Error al cargar anticipos',
        }
      );
    }
  }
);

export const fetchAnticiposOrden = createAsyncThunk(
  'anticipos/fetchAnticiposOrden',
  async (ordenId, { rejectWithValue }) => {
    try {
      const response = await axios.get(`${API}/orden-anticipos/ordenes/${ordenId}/anticipos`);
      return response.data?.data || [];
    } catch (error) {
      return rejectWithValue(
        error.response?.data || { message: 'Error al cargar los anticipos de la orden' }
      );
    }
  }
);

export const guardarAnticipos = createAsyncThunk(
  'anticipos/guardarAnticipos',
  async ({ ordenId, aplicaciones }, { rejectWithValue }) => {
    try {
      const response = await axios.post(
        `${API}/orden-anticipos/ordenes/${ordenId}/guardarAnticipos`,
        { aplicaciones }
      );

      return response.data;
    } catch (error) {
      return rejectWithValue(
        error.response?.data || {
          message: 'Error al guardar los anticipos',
        }
      );
    }
  }
);

export const fetchResumenFinanciero = createAsyncThunk(
  'anticipos/fetchResumenFinanciero',
  async (idPaciente, { rejectWithValue }) => {
    try {
      const response = await axios.post(
        `${API}/orden-anticipos/by-paciente`,
        {
          id_paciente: idPaciente,
        }
      );

      return response.data;
    } catch (error) {
      return rejectWithValue(
        error.response?.data || {
          message: 'Error al cargar el resumen financiero',
        }
      );
    }
  }
);


export const fetchInterfuerzaAnticipos = createAsyncThunk(
  'anticipos/fetchInterfuerzaAnticipos',
  async ({ page = 1 } = {}, { rejectWithValue }) => {
    try {
      const response = await axios.get(`${API}/anticipos/interfuerza-anticipos`, {
        params: { page },
      });

      return response.data;
    } catch (error) {
      return rejectWithValue(
        error.response?.data || {
          message: 'Error al consultar Interfuerza',
        }
      );
    }
  }
);

export const migrationAnticiposInterfuerza = createAsyncThunk(
  'anticipos/migrationAnticiposInterfuerza',
  async (
    {
      page,
      data,
      total_pagina,
      limit = 25,
      es_ultima_pagina,
      hubo_errores
    },
    { rejectWithValue }
  ) => {
    try {
      const response = await axios.post(
        `${API}/anticipos/interfuerza/migration`,
        {
          page,
          data,
          total_pagina,
          limit,
          es_ultima_pagina,
          hubo_errores
        }
      );

      return response.data;
    } catch (error) {
      return rejectWithValue(
        error.response?.data || {
          message: 'Error al migrar la página'
        }
      );
    }
  }
);

export const actualizarAnticiposRecientes = createAsyncThunk(
  'anticipos/actualizarAnticiposRecientes',
  async ({ limit = 25 } = {}, { rejectWithValue }) => {
    try {
      const response = await axios.post(
        `${API}/anticipos/interfuerza/actualizar-recientes`,
        { limit }
      );

      return response.data;
    } catch (error) {
      return rejectWithValue(
        error.response?.data || { message: 'Error al actualizar anticipos recientes' }
      );
    }
  }
);


const anticiposSlice = createSlice({
  name: 'anticipos',

  initialState: {
    list: [],
    anticipos: [],
    anticipo: null,
    id_paciente: '',
    page: 1,
    limit: 25,
    sortColumn: 'created_at',
    sortOrder: 'desc',
    searchTerm: '',
    meta: {
      total: 0,
      limit: 25,
      page: 1,
      last_page: 1,
    },
    resumen: null,
    status: 'idle',
    guardando: false,
    error: null,
    interfuerzaTotal: 0,
    interfuerzaStatus: 'idle',
    interfuerzaError: null,
    historialCompleto: true
  },

  reducers: {
    setPage: (state, action) => {
      state.page = action.payload;
    },

    setSort: (state, action) => {
      state.sortColumn = action.payload.sortColumn;
      state.sortOrder = action.payload.sortOrder;
    },

    setSearchTerm: (state, action) => {
      state.searchTerm = action.payload;
      state.page = 1;
    },

    clearAnticipo: (state) => {
      state.anticipo = null;
    },
    setPaciente: (state, action) => {
      state.id_paciente = action.payload;
      state.page = 1;
    },
    clearAnticiposDisponibles: (state) => {
      state.list = [];
    },
  },

  extraReducers: (builder) => {
    builder

      .addCase(fetchAnticipos.pending, (state) => {
        state.status = 'loading';
        state.error = null;
      })

      .addCase(fetchAnticipos.fulfilled, (state, action) => {
        state.status = 'succeeded';
        state.anticipos = action.payload?.data || [];
        state.meta = action.payload?.meta || state.meta;
        state.error = null;
      })

      .addCase(fetchAnticipos.rejected, (state, action) => {
        state.status = 'failed';
        state.error =
          action.payload?.message ||
          'Error al cargar los anticipos';
      })

      .addCase(fetchAnticipo.pending, (state) => {
        state.status = 'loading';
        state.error = null;
      })

      .addCase(fetchAnticipo.fulfilled, (state, action) => {
        state.status = 'succeeded';
        state.anticipo = action.payload?.data || null;
        state.error = null;
      })

      .addCase(fetchAnticipo.rejected, (state, action) => {
        state.status = 'failed';
        state.error =
          action.payload?.message ||
          'Error al cargar el anticipo';
      })

      .addCase(createAnticipo.pending, (state) => {
        state.status = 'loading';
        state.error = null;
      })

      .addCase(createAnticipo.fulfilled, (state, action) => {
        state.status = 'succeeded';
        state.error = null;

        if (action.payload?.data) {
          state.anticipos.unshift(action.payload.data);
        }
      })

      .addCase(createAnticipo.rejected, (state, action) => {
        state.status = 'failed';
        state.error =
          action.payload?.message ||
          'Error al crear el anticipo';
      })

      .addCase(updateAnticipo.pending, (state) => {
        state.status = 'loading';
        state.error = null;
      })

      .addCase(updateAnticipo.fulfilled, (state, action) => {
        state.status = 'succeeded';
        state.error = null;

        const updated = action.payload?.data;

        if (updated) {
          const index = state.anticipos.findIndex(
            (item) => item.id_anticipo === updated.id_anticipo
          );

          if (index !== -1) {
            state.anticipos[index] = updated;
          }

          state.anticipo = updated;
        }
      })

      .addCase(updateAnticipo.rejected, (state, action) => {
        state.status = 'failed';
        state.error =
          action.payload?.message ||
          'Error al actualizar el anticipo';
      })

      .addCase(deleteAnticipo.pending, (state) => {
        state.status = 'loading';
        state.error = null;
      })

      .addCase(deleteAnticipo.fulfilled, (state, action) => {
        state.status = 'succeeded';
        state.error = null;

        state.anticipos = state.anticipos.filter(
          (item) => item.id_anticipo !== action.payload.id
        );

        if (state.anticipo?.id_anticipo === action.payload.id) {
          state.anticipo = null;
        }
      })

      .addCase(deleteAnticipo.rejected, (state, action) => {
        state.status = 'failed';
        state.error =
          action.payload?.message ||
          'Error al eliminar el anticipo';
      })

      .addCase(fetchAnticiposDisponibles.pending, (state) => {
        state.status = 'loading';
      })

      .addCase(fetchAnticiposDisponibles.fulfilled, (state, action) => {
        state.status = 'succeeded';
        state.list = action.payload;
      })

      .addCase(fetchAnticiposDisponibles.rejected, (state, action) => {
        state.status = 'failed';
        state.error =
          action.payload?.message ||
          'Error al cargar anticipos';
      })

      .addCase(guardarAnticipos.pending, (state) => {
        state.guardando = true;
      })

      .addCase(guardarAnticipos.fulfilled, (state) => {
        state.guardando = false;
      })

      .addCase(guardarAnticipos.rejected, (state) => {
        state.guardando = false;
      })

      .addCase(fetchResumenFinanciero.pending, (state) => {
        state.resumenLoading = true;
      })

      .addCase(fetchResumenFinanciero.fulfilled, (state, action) => {
        state.resumen = action.payload;
        state.resumenLoading = false;
      })

      .addCase(fetchResumenFinanciero.rejected, (state) => {
        state.resumenLoading = false;
      })

      // NUEVO
      .addCase(fetchInterfuerzaAnticipos.pending, (state) => {
        state.interfuerzaStatus = 'loading';
        state.interfuerzaError = null;
      })

      .addCase(fetchInterfuerzaAnticipos.fulfilled, (state, action) => {
        console.log('fetchInterfuerzaAnticipos.fulfilled', action.payload);
        state.interfuerzaStatus = 'succeeded';
        state.interfuerzaTotal = action.payload?.count || 0;
      })

      .addCase(fetchInterfuerzaAnticipos.rejected, (state, action) => {
        state.interfuerzaStatus = 'failed';
        state.interfuerzaError =
          action.payload?.message || 'Error al consultar Interfuerza';
      })

      .addCase(migrationAnticiposInterfuerza.rejected, (state, action) => {
        state.interfuerzaError =
          action.payload?.message || 'Error al migrar la página';
      })
      .addCase(actualizarAnticiposRecientes.pending, (state) => {
        state.syncRecientesStatus = 'loading';
      })

      .addCase(actualizarAnticiposRecientes.fulfilled, (state, action) => {
        state.syncRecientesStatus = 'succeeded';
        state.historialCompleto = action.payload?.historial_completo ?? state.historialCompleto;
      })

      .addCase(actualizarAnticiposRecientes.rejected, (state, action) => {
        state.syncRecientesStatus = 'failed';
        state.interfuerzaError =
          action.payload?.message || 'Error al actualizar anticipos recientes';
      });
  },
});

export const {
  setPage,
  setSort,
  setSearchTerm,
  setPaciente,
  clearAnticipo,
  clearAnticiposDisponibles,
} = anticiposSlice.actions;

export default anticiposSlice.reducer;