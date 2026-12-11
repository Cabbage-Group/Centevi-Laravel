import React, { useEffect, useRef, useState } from 'react';
import { Select, Spin } from 'antd';
import axios from 'axios';
import API from '../../../config/config.js';

const toOption = (o) => ({
  value: o.id_orden,
  label: `#${o.nro_orden_id} · ${o.nro_cotizacion || 'S/C'} · ${(o.paciente || '').trim() || 'Sin paciente'}`,
});

const OrdenRelacionadaSelect = ({ value, onChange, disabled, excluirId }) => {
  const [options, setOptions] = useState([]);
  const [selectedOption, setSelectedOption] = useState(null);
  const [loading, setLoading] = useState(false);
  const timer = useRef(null);
  const reqId = useRef(0);

  const buscar = async (q) => {
    const id = ++reqId.current;
    setLoading(true);
    try {
      const { data } = await axios.get(`${API}/ordenes-cortesia/buscar`, { params: { q, excluir: excluirId || undefined } });
      if (id !== reqId.current) return;
      setOptions((data?.data || []).map(toOption));
    } catch (e) {
      if (id === reqId.current) setOptions([]);
    } finally {
      if (id === reqId.current) setLoading(false);
    }
  };

  const handleSearch = (q) => {
    clearTimeout(timer.current);
    timer.current = setTimeout(() => buscar(q), 1000);
  };

  useEffect(() => {
    buscar('');
    return () => clearTimeout(timer.current);
  }, []);

  // Precarga la etiqueta de la orden ya seleccionada (edición)
  useEffect(() => {
    if (!value || options.some((o) => o.value === value) || selectedOption?.value === value) return;
    axios.get(`${API}/ordenes-cortesia/buscar`, { params: { id: value } })
      .then(({ data }) => {
        const o = data?.data?.[0];
        if (o) setSelectedOption(toOption(o));
      })
      .catch(() => {});
  }, [value]);

  const opciones = selectedOption && !options.some((o) => o.value === selectedOption.value)
    ? [selectedOption, ...options]
    : options;

  return (
    <Select
      showSearch
      allowClear
      value={value || undefined}
      placeholder="Buscar por nro. orden, cotización o paciente"
      filterOption={false}
      onSearch={handleSearch}
      onChange={(v, opt) => {
        setSelectedOption(opt && !Array.isArray(opt) ? { value: opt.value, label: opt.label } : null);
        onChange(v ?? null);
      }}
      notFoundContent={loading ? <Spin size="small" /> : 'Sin resultados'}
      options={opciones}
      disabled={disabled}
      style={{ width: '100%', height: '40px' }}
    />
  );
};

export default OrdenRelacionadaSelect;
