'use strict';

/**
 * dashboard.js — RSProyecto Texpro
 *
 * 2026-04-23: filtros client-side en tabla Ventas del Mes
 * 2026-04-24: módulo Alertas agregado al sidebar
 * 2026-04-24: fix(lint) — eliminada función setHTML no utilizada
 * 2026-06-04: fix — ruta alertas corregida a ../../alertas/index.html
 * 2026-06-08: fix — todas las rutas del sidebar corregidas a nueva estructura anidada
 * 2026-06-08: fix — eliminadas funciones del Panel Coordinador
 * 2026-06-08: feat — cartera: eliminadas cards Activos/Recuperados/SinCompras;
 *                    agregada card Activos Mes Actual (fija al mes real del servidor)
 * 2026-06-09: fix — agrega enlace Historial Cliente al sidebar
 * 2026-06-10: feat — cartera: 5 KPIs desde /api/cartera (Total, Activos, Inactivos, Nuevos,
 *                    Recuperados); elimina lista-KPI redundante del HTML
 * 2026-06-11: fix — descuentos redondeados (sin decimales) en KPI global,
 *                    tabla vendedores y tabla ventas del mes
 * 2026-06-15: fix — sidebar estandarizado: Ventas → Ventas Asignadas, Historial → Historial Cliente
 */

(function () {
  const guard = window.VentasRequestGuard;

  const API        = '/api/dashboard';
  const API_CART   = '/api/cartera';
  const API_COT    = '/api/cotizaciones';
  const token      = () => localStorage.getItem('token');
  const CONCURRENCIA_DASHBOARD = 2;
  const ESPERA_SOLICITUD_MS = 65000;

  let graficoEvolucion              = null;
  let graficoClientesDistribucion   = null;
  let usuarioSesion                 = null;

  function apiCotizacionesDashboard() {
    const area = String(usuarioSesion?.area ?? '').trim().toLowerCase().replace(/[^a-z]+/g, '_');
    const esJefatura = area === 'jefatura_comercial' || (usuarioSesion?.perfiles ?? []).some(perfil =>
      ['jefe_comercial','jefatura_comercial'].includes(perfil.codigo) && (perfil.activo ?? true));
    return esJefatura ? `${API_COT}/dashboard` : API_COT;
  }
  let cotizacionesDetalle;
  let cotizacionActiva;
  let periodoCotizaciones;
  let cotizacionesMesDisponible = true;
  let carteraDetalle;
  let cotizacionesPreviewActivo     = 'month';
  let guiasDespachoResumen          = null;
  let guiasDespachoPreviewAbierto    = false;
  let guiasDespachoDetalleCache     = new Map();
  let guiasDespachoDetalleActivo    = null;
  let ventasCompartidasRecibidas    = { rows: [], totales: { folios: 0, monto: 0 } };
  let ventasCompartidasEntregadas   = { rows: [], totales: { folios: 0, monto: 0 } };

  let filtroVendedorActivo = '';
  let tiposActivos = new Set(['F', 'N', 'D']);

  const MESES_NOMBRE = ['Enero','Febrero','Marzo','Abril','Mayo','Junio','Julio','Agosto','Septiembre','Octubre','Noviembre','Diciembre'];

  function formatCLP(v) {
    if (v == null || v === '') return '-';
    return new Intl.NumberFormat('es-CL', { style:'currency', currency:'CLP', maximumFractionDigits:0 }).format(Number(v));
  }

  function setText(id, value) {
    const el = document.getElementById(id);
    if (!el) return;
    if (window.TexproText?.displayText) {
      el.textContent = window.TexproText.displayText(value, '');
      return;
    }
    el.textContent = value;
  }

  function escHtml(s) {
    if (s == null) return '';
    return String(s).replace(/&/g, '&amp;').replace(/</g, '&lt;').replace(/>/g, '&gt;').replace(/"/g, '&quot;').replace(/'/g, '&#x27;');
  }

  const DATO_VACIO_MARCADORES = new Set([
    '-',
    'undefined',
    'null',
  ]);

  function normalizarDatoVisual(valor) {
    if (window.TexproText?.displayValue) {
      return window.TexproText.displayValue(valor, '-');
    }
    if (valor === null || valor === undefined) return '-';
    const texto = String(valor);
    const limpio = texto.trim();
    if (!limpio) return '-';
    if (DATO_VACIO_MARCADORES.has(limpio)) return '-';
    return texto;
  }

  function formatFechaCorta(valor) {
    const texto = normalizarDatoVisual(valor);
    if (texto === '-') return '-';
    const partes = String(texto).split('-');
    if (partes.length === 3 && /^\d{4}$/.test(partes[0])) {
      return `${partes[2]}-${partes[1]}-${partes[0]}`;
    }
    const fecha = new Date(texto);
    if (!Number.isNaN(fecha.getTime())) {
      return fecha.toLocaleDateString('es-CL');
    }
    return texto;
  }

  function formatNumeroSeguro(valor, fallback = '-') {
    const numero = Number(valor);
    return Number.isFinite(numero) ? numero.toLocaleString('es-CL') : fallback;
  }

  function renderDatoTexto(valor) {
    return escHtml(normalizarDatoVisual(valor));
  }

  function renderDatoEnlace(valor, tipo = 'texto') {
    const limpio = normalizarDatoVisual(valor);
    if (limpio === '-') return '-';

    const safe = escHtml(limpio);
    if (tipo === 'email') {
      return `<a href="mailto:${safe}" style="color:var(--color-primary);text-decoration:none" title="${safe}">${safe}</a>`;
    }
    if (tipo === 'tel') {
      return `<a href="tel:${safe}" style="color:var(--color-primary);text-decoration:none">${safe}</a>`;
    }
    return safe;
  }

  function periodoActual() {
    const hoy = new Date();
    return {
      mes: hoy.getMonth() + 1,
      anio: hoy.getFullYear(),
    };
  }

  function formatPctDescuento(valor) {
    if (valor === null || valor === undefined || valor === '') return '-';
    const n = Number(valor);
    if (!Number.isFinite(n)) return '-';
    return `${Math.round(n)}%`;
  }

  function renderVendedoresFooter(totalVentas = 0, ventaRealLista = 0, descuento = null) {
    const tfoot = document.getElementById('tfootVendedores');
    if (!tfoot) return;
    const descuentoHtml = descuento === null || descuento === undefined || descuento === ''
      ? '-'
      : formatPctDescuento(descuento);
    tfoot.innerHTML = `<tr>
      <td colspan="3"><strong>Total</strong></td>
      <td style="text-align:right"><strong>${formatCLP(totalVentas)}</strong></td>
      <td style="text-align:right"><strong>${formatCLP(ventaRealLista)}</strong></td>
      <td style="text-align:right"><strong>${descuentoHtml}</strong></td>
    </tr>`;
  }

  function renderVendedoresVacios() {
    const tbody = document.getElementById('tbodyVendedores');
    if (tbody) {
      tbody.innerHTML = '<tr class="tabla-empty"><td colspan="6">Sin datos</td></tr>';
    }
    renderVendedoresFooter(0, 0, null);
  }

  function renderVentasCompartidasRecibidasFooter(totalFolios = 0, totalMonto = 0) {
    const tfoot = document.getElementById('tfootVentasCompartidasRecibidas');
    if (!tfoot) return;
    tfoot.innerHTML = `<tr>
      <td colspan="2"><strong>Total</strong></td>
      <td style="text-align:right"><strong>${Number(totalFolios || 0).toLocaleString('es-CL')}</strong></td>
      <td style="text-align:right"><strong>${formatCLP(totalMonto)}</strong></td>
    </tr>`;
  }

  function renderVentasCompartidasRecibidasEmpty(mensaje = 'Sin ventas compartidas recibidas para el período seleccionado.') {
    const tbody = document.getElementById('tbodyVentasCompartidasRecibidas');
    const badge = document.getElementById('badgeVentasCompartidasRecibidas');
    if (tbody) {
      tbody.innerHTML = `<tr class="tabla-empty"><td colspan="4">${escHtml(mensaje)}</td></tr>`;
    }
    if (badge) badge.textContent = '0 registros';
    renderVentasCompartidasRecibidasFooter(0, 0);
  }

  function renderVentasCompartidasRecibidas() {
    const tbody = document.getElementById('tbodyVentasCompartidasRecibidas');
    const badge = document.getElementById('badgeVentasCompartidasRecibidas');
    if (!tbody) return;

    const rows = Array.isArray(ventasCompartidasRecibidas.rows) ? ventasCompartidasRecibidas.rows : [];
    const totales = ventasCompartidasRecibidas.totales || {};

    if (!rows.length) {
      renderVentasCompartidasRecibidasEmpty();
      return;
    }

    tbody.innerHTML = rows.map(row => {
      const codigo = String(row.CodigoAsignador || '').trim();
      const nombre = String(row.NombreAsignador || '').trim();
      return `
        <tr>
          <td><strong>${escHtml(codigo) || '—'}</strong></td>
          <td>${escHtml(nombre) || escHtml(codigo) || '—'}</td>
          <td>${Number(row.FoliosAsignados || 0).toLocaleString('es-CL')}</td>
          <td style="text-align:right">${formatCLP(row.MontoAsignado || 0)}</td>
        </tr>`;
    }).join('');

    if (badge) {
      badge.textContent = `${rows.length.toLocaleString('es-CL')} registros`;
    }

    renderVentasCompartidasRecibidasFooter(totales.folios ?? 0, totales.monto ?? 0);
  }

  function renderVentasCompartidasEntregadasFooter(totalFolios = 0, totalMonto = 0) {
    const tfoot = document.getElementById('tfootVentasCompartidasEntregadas');
    if (!tfoot) return;
    tfoot.innerHTML = `<tr>
      <td colspan="5"><strong>Total</strong></td>
      <td style="text-align:right"><strong>${Number(totalFolios || 0).toLocaleString('es-CL')}</strong></td>
      <td style="text-align:right"><strong>${formatCLP(totalMonto)}</strong></td>
    </tr>`;
  }

  function renderVentasCompartidasEntregadasEmpty(mensaje = 'Sin ventas compartidas entregadas para el período seleccionado.') {
    const tbody = document.getElementById('tbodyVentasCompartidasEntregadas');
    const badge = document.getElementById('badgeVentasCompartidasEntregadas');
    const section = document.getElementById('seccionCompartidasEntregadas');
    if (tbody) {
      tbody.innerHTML = `<tr class="tabla-empty"><td colspan="7">${escHtml(mensaje)}</td></tr>`;
    }
    if (badge) badge.textContent = '0 registros';
    if (section) section.hidden = true;
    renderVentasCompartidasEntregadasFooter(0, 0);
  }

  function renderVentasCompartidasEntregadas() {
    const tbody = document.getElementById('tbodyVentasCompartidasEntregadas');
    const badge = document.getElementById('badgeVentasCompartidasEntregadas');
    const section = document.getElementById('seccionCompartidasEntregadas');
    if (!tbody) return;

    const rows = Array.isArray(ventasCompartidasEntregadas.rows) ? ventasCompartidasEntregadas.rows : [];
    const totales = ventasCompartidasEntregadas.totales || {};

    if (!rows.length) {
      renderVentasCompartidasEntregadasEmpty();
      return;
    }

    if (section) section.hidden = false;

    tbody.innerHTML = rows.map(row => {
      const codAsignado = String(row.CodigoAsignado || '').trim();
      const nombreAsignado = String(row.NombreAsignado || '').trim();
      return `
        <tr>
          <td><strong>${escHtml(row.folio) || '—'}</strong></td>
          <td>${escHtml(String(row.fecha || '').slice(0, 10)) || '—'}</td>
          <td>${escHtml(row.cliente || '—')}</td>
          <td>${escHtml(codAsignado) || '—'}</td>
          <td>${escHtml(nombreAsignado) || escHtml(codAsignado) || '—'}</td>
          <td style="text-align:right">${Number(row.porcentaje || 0).toFixed(2)}%</td>
          <td style="text-align:right">${formatCLP(row.MontoAsignado || 0)}</td>
        </tr>`;
    }).join('');

    if (badge) {
      badge.textContent = `${rows.length.toLocaleString('es-CL')} registros`;
    }

    renderVentasCompartidasEntregadasFooter(totales.folios ?? 0, totales.monto ?? 0);
  }

  function mostrarEstadoDashboard(mensaje, tipo = 'error') {
    const el = document.getElementById('dashboardStatus');
    if (!el) return;
    el.hidden = false;
    el.dataset.tipo = tipo;
    el.textContent = mensaje;
  }


  function normalizarCodigosVendedor(vendedores) {
    const codigos = new Set();
    (Array.isArray(vendedores) ? vendedores : []).forEach(item => {
      const code = String(item?.cod_vendedor ?? item?.codVendedor ?? '').trim();
      if (code) codigos.add(code);
    });
    return Array.from(codigos);
  }

  function codigosCoordinadorUsuario(usuario = usuarioSesion) {
    return normalizarCodigosVendedor((Array.isArray(usuario?.vendedores) ? usuario.vendedores : []).filter(v => String(v?.tipo || '').toUpperCase() === 'C'));
  }

  if (window.Chart && window.ChartDataLabels) {
    window.Chart.register(window.ChartDataLabels);
  }


  async function verificarSesion() {
    if (!token()) { window.location.href = '../../varios/login/index.html'; return null; }
    try {
      let data;
      if (window.appSidebarReady) {
        data = await window.appSidebarReady;
      } else {
        const resultado = await guard.json('/api/auth/me', { headers:{ Authorization:`Bearer ${token()}` } });
        if (resultado.response.ok) data = resultado.data;
      }
      if (!data?.ok || !data.user) { window.location.href = '../../varios/login/index.html'; return null; }
      return data.user;
    } catch { if (guard.isLeaving()) return null; window.location.href = '../../varios/login/index.html'; return null; }
  }

  // ── Sidebar ──────────────────────────────────────────────────────────────────────────────────
  // Nombres estándar en todos los módulos del área ventas:
  //   Dashboard (activo) | Ventas Asignadas | Historial Cliente | Alertas
  const MODULOS = [
    { nombre:'Ventas Asignadas', icon:'&#128202;', url:'../ventas/index.html',                        area:['ventas','gerencia'] },
    { nombre:'Cotizaciones',     icon:'&#128188;', url:'../cotizaciones/index.html',                  area:['ventas','gerencia','administracion','admin'] },
    { nombre:'Historial Cliente',icon:'&#128203;', url:'../historial-cliente/index.html',             area:['ventas','gerencia'] },
    { nombre:'Bodega',         icon:'ðŸ­', url:'../../bodega/bodega/index.html',                    area:['bodega','produccion','gerencia'] },
    { nombre:'Producción',     icon:'⚙️', url:'../../produccion/produccion/index.html',             area:['produccion','gerencia'] },
    { nombre:'Serv. TEC',      icon:'ðŸ› ï¸', url:'../../servtecnico/servicio-tecnico/index.html',     area:['servicio-tecnico','servicio','gerencia'] },
    { nombre:'Laboratorio',    icon:'ðŸ§ª', url:'../../laboratorio/ingreso-muestras/index.html',      area:['laboratorio','gerencia'] },
    { nombre:'Cobranza',       icon:'ðŸ’°', url:'../../cobranza/cobranza/index.html',                area:['cobranza','contabilidad','gerencia'] },
    { nombre:'RRHH',           icon:'ðŸ‘¥', url:'../../rrhh/rrhh/index.html',                        area:['rrhh','gerencia'] },
    { nombre:'Contabilidad',   icon:'ðŸ“', url:'../../contabilidad/contabilidad/index.html',        area:['contabilidad','gerencia'] },
    { nombre:'Administración', icon:'🔧', url:'../../admin/admin/index.html',                      area:['admin'] },
  ];

  function cargarSidebar(usuario) {
    usuarioSesion = usuario || null;
    const ini = (usuario.nombre||'U').split(' ').slice(0,2).map(p=>p[0]).join('').toUpperCase();
    setText('userName',  usuario.nombre  || usuario.email);
    setText('userArea',  usuario.area    || '');
    setText('userAvatar', ini);
    setText('headerDate', new Date().toLocaleDateString('es-CL',
      { weekday:'long', year:'numeric', month:'long', day:'numeric' }));

    const nav      = document.getElementById('sidebarNav');
    const visibles = MODULOS.filter(m => {
      if (m.area === null) return true;
      if (usuario.is_admin) return true;
      return m.area.includes(usuario.area);
    });
    if (!window.__APP_SIDEBAR_LOADED__ && nav) nav.innerHTML = `<span class="nav-section-title">NAVEGACIÓN</span>
      <a class="nav-item active" href="#">
        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m3 9 9-7 9 7v11a2 2 0 0 1-2 2H5a2 2 0 0 1-2-2z"/><polyline points="9 22 9 12 15 12 15 22"/></svg>
        <span class="nav-label">Dashboard</span>
      </a>
      ${visibles.map(m=>`<a class="nav-item" href="${m.url}"><span style="font-size:1rem">${m.icon}</span><span class="nav-label">${m.nombre}</span></a>`).join('')}`;

    const btnLogout = document.getElementById('btnLogout');
    if (btnLogout && !window.__APP_SIDEBAR_LOADED__) btnLogout.addEventListener('click', () => {
      localStorage.removeItem('token'); localStorage.removeItem('user');
      window.location.href = '../../varios/login/index.html';
    });
    const sidebarToggle = document.getElementById('sidebarToggle');
    if (sidebarToggle && !window.__APP_SIDEBAR_LOADED__) sidebarToggle.addEventListener('click', () => {
      document.getElementById('sidebar').classList.toggle('sidebar--collapsed');
      document.getElementById('mainWrapper').classList.toggle('main-wrapper--expanded');
    });
    const headerMenuBtn = document.getElementById('headerMenuBtn');
    if (headerMenuBtn && !window.__APP_SIDEBAR_LOADED__) headerMenuBtn.addEventListener('click', () => {
      document.getElementById('sidebar').classList.toggle('mobile-open');
    });

    const filtroCartera = document.getElementById('filtroVendedorCartera');
    if (filtroCartera) {
      const codigos = normalizarCodigosVendedor(usuario?.vendedores || []);
      filtroCartera.innerHTML = [
        '<option value="">Todos mis códigos</option>',
        ...codigos.map(cod => `<option value="${escHtml(cod)}">${escHtml(cod)}</option>`)
      ].join('');
      filtroCartera.disabled = !codigos.length;
      filtroCartera.value = '';
      if (!filtroCartera.dataset.bound) {
        filtroCartera.addEventListener('change', () => actualizarDashboard());
        filtroCartera.dataset.bound = '1';
      }
    }
  }

  // Selectores mes/año
  function initSelectores() {
    const hoy    = new Date();
    const selMes = document.getElementById('filtroMes');
    if (selMes) {
      MESES_NOMBRE.forEach((m, i) => {
        const o = document.createElement('option');
        o.value = i + 1; o.textContent = m;
        if (i + 1 === hoy.getMonth() + 1) o.selected = true;
        selMes.appendChild(o);
      });
      if (!selMes.value) selMes.value = String(hoy.getMonth() + 1);
    }
    const selAnio = document.getElementById('filtroAnio');
    if (selAnio) {
      const primerAnio = document.getElementById('periodoSoloMuestras') ? 2025 : 2026;
      for (let y = hoy.getFullYear(); y >= primerAnio; y--) {
        const o = document.createElement('option');
        o.value = y; o.textContent = y;
        if (y === hoy.getFullYear()) o.selected = true;
        selAnio.appendChild(o);
      }
      if (!selAnio.value) selAnio.value = String(hoy.getFullYear());
    }
  }

  let ultimoPeriodoVentas;
  function getParams(soloMuestras = false) {
    const actual = periodoActual();
    const mesSeleccionado = Number(document.getElementById('filtroMes')?.value || actual.mes);
    const anioSeleccionado = Number(document.getElementById('filtroAnio')?.value || actual.anio);
    const mes = Number.isInteger(mesSeleccionado) && mesSeleccionado >= 1 && mesSeleccionado <= 12
      ? mesSeleccionado
      : actual.mes;
    if (anioSeleccionado === 2025 && !soloMuestras) return {...(ultimoPeriodoVentas ?? actual)};
    const anio = Number.isInteger(anioSeleccionado) && anioSeleccionado >= 2025
      ? anioSeleccionado
      : actual.anio;

    return {
      mes,
      anio
    };
  }

  function getCarteraParams() {
    const params = getParams();
    const codVendedor = document.getElementById('filtroVendedorCartera')?.value?.trim() || '';
    if (codVendedor) {
      params.cod_vendedor = codVendedor;
    }
    return params;
  }

  function actualizarTextoCartera(diasInactividad, diasRecuperacion) {
    const diasActivos = Number.isFinite(Number(diasInactividad)) ? Number(diasInactividad) : 90;
    const diasRec = Number.isFinite(Number(diasRecuperacion)) ? Number(diasRecuperacion) : 180;
    setText('carteraActivosDesc', `Compraron en los últimos ${diasActivos} días`);
    setText('carteraInactivosDesc', `Sin compras en más de ${diasActivos} días`);
    setText('carteraRecuperadosDesc', `Volvieron a comprar tras ${diasRec} días sin compras`);
  }

  // ── KPIs ──────────────────────────────────────────────────────────────────────────────────
  function mostrarResumen(data) {
    const { totalVentas, meta, progreso, pctDescuentoGlobal } = data;
    setText('kpiTotalVentas', formatCLP(totalVentas));
    setText('kpiMeta',        formatCLP(meta));
    const descRedondeado = pctDescuentoGlobal > 0 ? Math.round(Number(pctDescuentoGlobal)) : 0;
    setText('kpiDescuento',   descRedondeado > 0 ? `${descRedondeado}%` : '0%');
    const pct  = Math.min(progreso, 100);
    setText('kpiProgresoPct', `${progreso}%`);
    const fill = document.getElementById('progresoFill');
    if (fill) {
      fill.style.width      = `${pct}%`;
      fill.style.background = progreso >= 100 ? 'var(--color-primary)' : progreso >= 70 ? 'var(--color-accent)' : 'var(--color-danger)';
    }
  }

  function nuevoContextoDetalle(filtros) {
    return {filtros, token:token(), controller:new AbortController(), solicitudes:new Map()};
  }

  function detalleVigente(contexto) {
    return !contexto.controller.signal.aborted && contexto.token === token() && !guard.isLeaving();
  }

  function solicitarLista(contexto, ruta, filtros = contexto.filtros) {
    const url = `${ruta}?${new URLSearchParams(filtros)}`;
    if (!contexto.solicitudes.has(url)) {
      const solicitud = guard.json(url, {
        signal:contexto.controller.signal, headers:{Authorization:`Bearer ${contexto.token}`},
      }).then(({response, data}) => {
        if (!response.ok || !data?.ok) throw new Error(data?.error || 'No se pudo cargar el listado.');
        return data;
      }).catch(error => {
        contexto.solicitudes.delete(url);
        throw error;
      });
      contexto.solicitudes.set(url, solicitud);
    }
    return contexto.solicitudes.get(url);
  }

  function estadoListado(tbody, columnas, texto, reintentar) {
    if (!tbody) return;
    tbody.replaceChildren();
    const fila = tbody.insertRow();
    fila.className = 'tabla-empty';
    const celda = fila.insertCell();
    celda.colSpan = columnas;
    const estado = document.createElement('span');
    estado.setAttribute('role', 'status');
    estado.textContent = texto;
    celda.append(estado);
    if (reintentar) {
      const boton = document.createElement('button');
      boton.type = 'button';
      boton.className = 'btn-buscar btn-buscar--ghost';
      boton.textContent = 'Reintentar';
      boton.addEventListener('click', reintentar, {once:true});
      celda.append(' ', boton);
    }
  }

  function prepararListado(tbody) {
    tbody.replaceChildren();
    tbody.setAttribute('aria-busy', 'true');
  }

  function mostrarCotizaciones(data, filtros) {
    cotizacionesDetalle = nuevoContextoDetalle(filtros);
    cotizacionesDetalle.resumenMes = data.mes || {};
    const total = data.total || {};
    mostrarIndicadoresCotizacionesMes();
    setText('cotizacionesTotalCount', Number(total.totalCotizaciones || 0).toLocaleString('es-CL'));
    setText('cotizacionesTotalMonto', formatCLP(total.montoCotizado || 0));
    const abierto = document.querySelector('[data-cot-body]:not([hidden])');
    if (abierto) void cargarVistaCotizaciones(abierto.dataset.cotBody);
  }

  function mostrarIndicadoresCotizacionesMes() {
    const mes = cotizacionesMesDisponible ? cotizacionesDetalle?.resumenMes : null;
    setText('cotizacionesMesCount', mes ? Number(mes.totalCotizaciones || 0).toLocaleString('es-CL') : '—');
    setText('cotizacionesMesMonto', mes ? formatCLP(mes.montoCotizado || 0) : '—');
  }

  function actualizarPeriodoCotizaciones(seleccion) {
    periodoCotizaciones = etiquetaPeriodo(seleccion);
    const disponible = apiCotizacionesDashboard() === API_COT || seleccion.anio >= 2026;
    const cambioDisponibilidad = cotizacionesMesDisponible !== disponible;
    cotizacionesMesDisponible = disponible;
    setText('cotizacionesMesEtiqueta', `COTIZACIONES — ${periodoCotizaciones.toLocaleUpperCase('es-CL')}`);
    if (cotizacionesPreviewActivo === 'month') setText('cotizacionesPreviewBadge', periodoCotizaciones);
    const aviso = document.getElementById('cotizacionesMesAviso');
    if (aviso) aviso.hidden = disponible;
    if (cambioDisponibilidad) {
      mostrarIndicadoresCotizacionesMes();
      if (!disponible && cotizacionesPreviewActivo === 'month') cerrarDetalleCotizacion();
    }
    return cambioDisponibilidad;
  }

  function setCotizacionesPreview(tipo, abrirDetalle = true) {
    cotizacionesPreviewActivo = tipo === 'total' ? 'total' : 'month';

    document.querySelectorAll('[data-cot-preview]').forEach(card => {
      const active = card.dataset.cotPreview === cotizacionesPreviewActivo;
      card.classList.toggle('is-active', active);
      const btn = card.querySelector('.cartera-card-btn');
      if (btn) btn.setAttribute('aria-expanded', active && abrirDetalle ? 'true' : 'false');
      const body = card.querySelector('[data-cot-body]');
      if (body) body.hidden = !(active && abrirDetalle);
    });

    setText('cotizacionesPreviewTitulo', cotizacionesPreviewActivo === 'total'
      ? 'Cotizaciones históricas'
      : 'Cotizaciones del mes');
    setText('cotizacionesPreviewSubtitulo', cotizacionesPreviewActivo === 'total'
      ? 'Resumen general, estado y detalle histórico de cotizaciones.'
      : 'Resumen general, estado y detalle del período seleccionado.');
    setText('cotizacionesPreviewBadge', cotizacionesPreviewActivo === 'total' ? 'Históricas' : (periodoCotizaciones || 'Mes seleccionado'));
    if (abrirDetalle) void cargarVistaCotizaciones(cotizacionesPreviewActivo);
  }

  function ensureCotizacionesSection() {
    if (document.getElementById('seccionCotizacionesDashboard')) return;

    const carteraSection = document.getElementById('seccionCartera');
    if (!carteraSection) return;

    const section = document.createElement('section');
    section.className = 'tabla-seccion cotizaciones-panel';
    section.id = 'seccionCotizacionesDashboard';
    section.innerHTML = `
      <div class="cartera-header cotizaciones-preview-header">
        <div>
          <h3 class="cartera-titulo" id="cotizacionesPreviewTitulo">Cotizaciones del mes</h3>
          <span class="cartera-subtitulo" id="cotizacionesPreviewSubtitulo">Resumen de cotizaciones y detalle por documento.</span>
        </div>
        <span class="tabla-badge" id="cotizacionesPreviewBadge">Mes seleccionado</span>
      </div>

      <div class="cartera-cards cotizaciones-summary-cards">
        <div class="cartera-card cartera-card--cotizacion" data-cot-preview="month">
          <button class="cartera-card-btn" type="button" data-cot-toggle="month" aria-expanded="false">
            <div class="cartera-card-icono">
              <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M4 6h16M4 12h16M4 18h16"/>
              </svg>
            </div>
            <div class="cartera-card-info">
              <span class="cartera-card-label" id="cotizacionesMesEtiqueta">COTIZACIONES DEL MES</span>
              <span class="cartera-card-count" id="cotizacionesMesCount">—</span>
              <span class="cartera-card-desc">Monto cotizado: <strong id="cotizacionesMesMonto">—</strong></span>
              <span class="cartera-card-desc" id="cotizacionesMesAviso" hidden>Período no disponible para Jefatura.</span>
            </div>
            <svg class="cartera-chevron" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>
          </button>
          <div class="cartera-lista cotizaciones-card__body" data-cot-body="month" hidden>
            <div class="cartera-tabla-wrapper cotizaciones-tabla-wrapper">
              <table class="dash-tabla cartera-tabla cotizaciones-tabla">
                <thead>
                  <tr>
                    <th>N° Cotización</th>
                    <th>Fecha</th>
                    <th>Cliente / Razón social</th>
                    <th>Vendedor</th>
                    <th style="text-align:center">Estado</th>
                    <th style="text-align:right">Total</th>
                    <th style="text-align:center">Acción</th>
                  </tr>
                </thead>
                <tbody id="tbodyCotizacionesPreviewMonth">
                </tbody>
              </table>
            </div>
          </div>
        </div>

        <div class="cartera-card cartera-card--cotizacion" data-cot-preview="total">
          <button class="cartera-card-btn" type="button" data-cot-toggle="total" aria-expanded="false">
            <div class="cartera-card-icono">
              <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M12 2v20M5 5h14M5 19h14"/>
              </svg>
            </div>
            <div class="cartera-card-info">
              <span class="cartera-card-label">COTIZACIONES HISTÓRICAS</span>
              <span class="cartera-card-count" id="cotizacionesTotalCount">—</span>
              <span class="cartera-card-desc">Monto histórico: <strong id="cotizacionesTotalMonto">—</strong></span>
            </div>
            <svg class="cartera-chevron" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>
          </button>
          <div class="cartera-lista cotizaciones-card__body" data-cot-body="total" hidden>
            <div class="cartera-tabla-wrapper cotizaciones-tabla-wrapper">
              <table class="dash-tabla cartera-tabla cotizaciones-tabla">
                <thead>
                  <tr>
                    <th>N° Cotización</th>
                    <th>Fecha</th>
                    <th>Cliente / Razón social</th>
                    <th>Vendedor</th>
                    <th style="text-align:center">Estado</th>
                    <th style="text-align:right">Total</th>
                    <th style="text-align:center">Acción</th>
                  </tr>
                </thead>
                <tbody id="tbodyCotizacionesPreviewTotal">
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>
    `;

    carteraSection.insertAdjacentElement('afterend', section);

    section.querySelectorAll('[data-cot-toggle]').forEach(btn => {
      btn.addEventListener('click', () => {
        const tipo = String(btn.dataset.cotToggle || 'month');
        const abrir = cotizacionesPreviewActivo !== tipo || btn.getAttribute('aria-expanded') !== 'true';
        setCotizacionesPreview(tipo, abrir);
      });
    });
  }

  function renderCotizacionesPreview(tbody, lista) {
    if (!Array.isArray(lista) || !lista.length) {
      estadoListado(tbody, 7, 'Sin cotizaciones para mostrar');
      return;
    }

    tbody.innerHTML = lista.map(item => `
        <tr>
          <td><strong>N° ${escHtml(item.CotNum) || '—'}</strong></td>
          <td>${escHtml(item.fecha_formato) || '—'}</td>
          <td>${escHtml(item.Cliente || item.cliente || item.CodAux) || '—'}</td>
          <td>${escHtml(item.vendedor_nombre || item.VenCod) || '—'}</td>
          <td style="text-align:center">${escHtml(item.CtEstado || '—')}</td>
          <td style="text-align:right">${formatCLP(item.CtMonto || 0)}</td>
          <td style="text-align:center">
            <button class="btn-buscar btn-buscar--ghost" type="button" data-cot-detalle="${escHtml(item.CotNum)}">Ver detalle</button>
          </td>
        </tr>
      `).join('');

    tbody.querySelectorAll('[data-cot-detalle]').forEach(btn => {
      btn.addEventListener('click', () => abrirDetalleCotizacion(btn.dataset.cotDetalle));
    });
  }

  async function cargarVistaCotizaciones(tipo) {
    const contexto = cotizacionesDetalle;
    const tbody = document.getElementById(tipo === 'total' ? 'tbodyCotizacionesPreviewTotal' : 'tbodyCotizacionesPreviewMonth');
    if (!tbody) return;
    if (tipo === 'month' && !cotizacionesMesDisponible) {
      tbody.removeAttribute('aria-busy');
      estadoListado(tbody, 7, 'El detalle mensual de Jefatura está disponible desde 2026.');
      return;
    }
    if (!contexto || !detalleVigente(contexto)) return;
    const vistaVigente = () => detalleVigente(contexto) && (tipo === 'total' || cotizacionesMesDisponible);
    prepararListado(tbody);
    try {
      const data = await solicitarLista(contexto, apiCotizacionesDashboard()+'/vista',
        {...contexto.filtros, alcance:tipo === 'total' ? 'total' : 'mes'});
      if (vistaVigente()) renderCotizacionesPreview(tbody, data.preview);
    } catch (error) {
      if (vistaVigente()) estadoListado(tbody, 7, error.message, () => cargarVistaCotizaciones(tipo));
    } finally {
      if (detalleVigente(contexto)) tbody.removeAttribute('aria-busy');
    }
  }

  function guiasDespachoLista() {
    return Array.isArray(guiasDespachoResumen?.guias) ? guiasDespachoResumen.guias : [];
  }

  function renderGuiasDespachoPreview() {
    const tbody = document.getElementById('tbodyGuiasDespacho');
    const badge = document.getElementById('guiasDespachoBadge');
    const totalBadge = document.getElementById('guiasDespachoTotalBadge');
    const count = document.getElementById('guiasDespachoCount');
    const monto = document.getElementById('guiasDespachoMonto');
    const totalGuias = document.getElementById('kpiTotalGuias');
    if (!tbody) return;

    const resumen = guiasDespachoResumen?.resumen || {};
    const guias = guiasDespachoLista();

    if (count) {
      count.textContent = Number(resumen.total_folios || 0).toLocaleString('es-CL');
    }
    if (monto) {
      monto.textContent = formatCLP(resumen.total_monto || 0);
    }
    if (totalGuias) {
      totalGuias.textContent = formatCLP(resumen.total_monto || 0);
    }
    if (badge) {
      const periodo = guiasDespachoResumen?.periodo || {};
      const nombreMes = MESES_NOMBRE[(Number(periodo.mes || 0) - 1)] || 'Mes';
      badge.textContent = periodo.mes && periodo.anio
        ? `${nombreMes} ${periodo.anio}`
        : 'Periodo seleccionado';
    }
    if (totalBadge) {
      totalBadge.textContent = `${Number(resumen.total_folios || 0).toLocaleString('es-CL')} registros`;
    }

    if (!guias.length) {
      tbody.innerHTML = '<tr class="tabla-empty"><td colspan="6">Sin guías de despacho para mostrar</td></tr>';
      if (totalGuias) {
        totalGuias.textContent = formatCLP(0);
      }
      return;
    }

    tbody.innerHTML = guias.map(row => `
      <tr>
        <td><strong>${escHtml(row.Folio) || '—'}</strong></td>
        <td>${escHtml(row.fecha_formato || '—')}</td>
        <td><code>${escHtml(row.CodAux || '—')}</code></td>
        <td>${escHtml(row.cliente || '—')}</td>
        <td>${escHtml(row.vendedor_nombre || row.CodVendedor || '—')}</td>
        <td style="text-align:right">${formatCLP(row.monto || 0)}</td>
      </tr>
    `).join('');
  }

  function renderGuiasDespachoPreview() {
    const tbody = document.getElementById('tbodyGuiasDespacho');
    const badge = document.getElementById('guiasDespachoBadge');
    const totalBadge = document.getElementById('guiasDespachoTotalBadge');
    const count = document.getElementById('guiasDespachoCount');
    const monto = document.getElementById('guiasDespachoMonto');
    const totalGuias = document.getElementById('kpiTotalGuias');
    if (!tbody) return;

    const resumen = guiasDespachoResumen?.resumen || {};
    const guias = guiasDespachoLista();

    if (count) {
      count.textContent = Number(resumen.total_folios || 0).toLocaleString('es-CL');
    }
    if (monto) {
      monto.textContent = formatCLP(resumen.total_monto || 0);
    }
    if (totalGuias) {
      totalGuias.textContent = formatCLP(resumen.total_monto || 0);
    }
    if (badge) {
      const periodo = guiasDespachoResumen?.periodo || {};
      const nombreMes = MESES_NOMBRE[(Number(periodo.mes || 0) - 1)] || 'Mes';
      badge.textContent = periodo.mes && periodo.anio
        ? `${nombreMes} ${periodo.anio}`
        : 'Periodo seleccionado';
    }
    if (totalBadge) {
      totalBadge.textContent = `${Number(resumen.total_folios || 0).toLocaleString('es-CL')} registros`;
    }

    if (!guias.length) {
      tbody.innerHTML = '<tr class="tabla-empty"><td colspan="7">Sin guias de despacho para mostrar</td></tr>';
      if (totalGuias) {
        totalGuias.textContent = formatCLP(0);
      }
      return;
    }

    tbody.innerHTML = guias.map(row => `
      <tr class="guias-row">
        <td><strong>${renderDatoTexto(row.Folio)}</strong></td>
        <td>${renderDatoTexto(formatFechaCorta(row.fecha_formato || row.Fecha))}</td>
        <td><code>${renderDatoTexto(row.CodAux)}</code></td>
        <td>${renderDatoTexto(row.cliente)}</td>
        <td>${renderDatoTexto(row.vendedor_nombre || row.CodVendedor)}</td>
        <td style="text-align:right">${formatCLP(row.monto || 0)}</td>
        <td class="guias-accion-cell" style="text-align:center">
          <button class="btn-buscar btn-buscar--ghost guias-accion-btn" type="button" data-guias-detalle="${escHtml(row.Folio)}">Ver detalle</button>
        </td>
      </tr>
    `).join('');

    tbody.querySelectorAll('[data-guias-detalle]').forEach(btn => {
      btn.addEventListener('click', event => {
        event.stopPropagation();
        abrirDetalleGuia(btn.dataset.guiasDetalle);
      });
    });
  }

  function guiasDespachoDetalleKey(folio) {
    const params = getCarteraParams();
    const codVendedor = String(params.cod_vendedor || params.vendedor || '').trim();
    return [Number(params.mes || 0), Number(params.anio || 0), codVendedor, String(folio || '')].join('|');
  }

  function renderGuiasDespachoDetalleModal(data, folio) {
    const modal = document.getElementById('modalGuiaDespachoDashboard');
    const tbody = document.getElementById('tbodyDetalleGuiaDespachoDashboard');
    if (!modal || !tbody) return;

    const guia = data?.guia || {};
    const detalle = Array.isArray(data?.detalle) ? data.detalle : [];
    const monto = Number(guia.monto || 0);

    setText('modalGuiaDespachoDashboardTitulo', `Detalle de guia Nro ${guia.Folio || folio || '-'}`);
    setText('modalGuiaDespachoDashboardSubtitulo', guia.fecha_formato
      ? `Fecha ${formatFechaCorta(guia.fecha_formato)}`
      : 'Detalle de guia de despacho');
    setText('modalGuiaDespachoDashboardFolio', normalizarDatoVisual(guia.Folio || folio));
    setText('modalGuiaDespachoDashboardFecha', formatFechaCorta(guia.fecha_formato));
    setText('modalGuiaDespachoDashboardCliente', normalizarDatoVisual(guia.CodAux));
    setText('modalGuiaDespachoDashboardRazonSocial', normalizarDatoVisual(guia.cliente));
    setText('modalGuiaDespachoDashboardVendedor', normalizarDatoVisual(guia.vendedor_nombre || guia.CodVendedor));
    setText('modalGuiaDespachoDashboardTotal', formatCLP(monto));
    setText('modalGuiaDespachoDashboardFooter', formatCLP(monto));

    if (!detalle.length) {
      tbody.innerHTML = '<tr class="tabla-empty"><td colspan="5">Esta guia no posee lineas de detalle disponibles.</td></tr>';
      return;
    }

    tbody.innerHTML = detalle.map(row => `
      <tr>
        <td><code>${renderDatoTexto(row.CodProd)}</code></td>
        <td>${renderDatoTexto(row.DesProd)}</td>
        <td style="text-align:right">${formatNumeroSeguro(row.Cantidad, '0')}</td>
        <td style="text-align:right">${formatCLP(row.PrecioUnitario || 0)}</td>
        <td style="text-align:right"><strong>${formatCLP(row.TotLinea || 0)}</strong></td>
      </tr>
    `).join('');
  }

  async function abrirDetalleGuia(folio) {
    const modal = document.getElementById('modalGuiaDespachoDashboard');
    const tbody = document.getElementById('tbodyDetalleGuiaDespachoDashboard');
    if (!modal || !tbody || !folio) return;

    const key = guiasDespachoDetalleKey(folio);
    guiasDespachoDetalleActivo = key;
    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    setText('modalGuiaDespachoDashboardTitulo', `Detalle guia Nro ${folio}`);
    setText('modalGuiaDespachoDashboardSubtitulo', '');
    setText('modalGuiaDespachoDashboardFolio', renderDatoTexto(folio));
    setText('modalGuiaDespachoDashboardFecha', '-');
    setText('modalGuiaDespachoDashboardCliente', '-');
    setText('modalGuiaDespachoDashboardRazonSocial', '-');
    setText('modalGuiaDespachoDashboardVendedor', '-');
    setText('modalGuiaDespachoDashboardTotal', formatCLP(0));
    setText('modalGuiaDespachoDashboardFooter', formatCLP(0));
    tbody.replaceChildren();

    const cached = guiasDespachoDetalleCache.get(key);
    if (cached) {
      renderGuiasDespachoDetalleModal(cached, folio);
      return;
    }

    try {
      const {response: res, data} = await guard.json(`${API}/guias-despacho/detalle/${encodeURIComponent(folio)}?${new URLSearchParams(getCarteraParams())}`, {
        headers: { Authorization: `Bearer ${token()}` },
      });
      if (!res.ok || !data.ok) {
        throw new Error(data.error || 'No se pudo cargar el detalle de la guia');
      }
      guiasDespachoDetalleCache.set(key, data);
      if (guiasDespachoDetalleActivo === key) {
        renderGuiasDespachoDetalleModal(data, folio);
      }
    } catch (err) { if (guard.isLeaving() || err.name === 'AbortError') return;
      console.error('[abrirDetalleGuia]', err);
      if (guiasDespachoDetalleActivo !== key) return;
      tbody.innerHTML = '<tr class="tabla-empty"><td colspan="5">No fue posible cargar el detalle de la guia.</td></tr>';
      setText('modalGuiaDespachoDashboardSubtitulo', 'No fue posible cargar el detalle de la guia.');
    }
  }

  function cerrarDetalleGuia() {
    const modal = document.getElementById('modalGuiaDespachoDashboard');
    if (!modal) return;
    modal.classList.remove('is-open');
    modal.setAttribute('aria-hidden', 'true');
    guiasDespachoDetalleActivo = null;
  }

  function setGuiasDespachoPreview(abrir = true) {
    guiasDespachoPreviewAbierto = !!abrir;
    const card = document.querySelector('[data-guias-preview="month"]');
    if (!card) return;

    const btn = card.querySelector('[data-guias-toggle]');
    const body = card.querySelector('[data-guias-body]');
    card.classList.toggle('is-open', guiasDespachoPreviewAbierto);
    if (btn) btn.setAttribute('aria-expanded', guiasDespachoPreviewAbierto ? 'true' : 'false');
    if (body) body.hidden = !guiasDespachoPreviewAbierto;
  }

  function ensureGuiasSection() {
    if (document.getElementById('seccionGuiasDespachoDashboard')) return;

    const cotizacionesSection = document.getElementById('seccionCotizacionesDashboard');
    const anchor = cotizacionesSection || document.getElementById('seccionCartera');
    if (!anchor) return;

    const section = document.createElement('section');
    section.className = 'tabla-seccion guias-panel';
    section.id = 'seccionGuiasDespachoDashboard';
    section.innerHTML = `
      <div class="cartera-header guias-preview-header">
        <div>
          <h3 class="cartera-titulo">Guias de despacho</h3>
          <span class="cartera-subtitulo">Resumen y detalle del periodo seleccionado.</span>
        </div>
        <span class="tabla-badge" id="guiasDespachoBadge">Periodo seleccionado</span>
      </div>

      <div class="cartera-cards guias-summary-cards">
        <div class="cartera-card cartera-card--guias" data-guias-preview="month">
          <button class="cartera-card-btn" type="button" data-guias-toggle aria-expanded="false">
            <div class="cartera-card-icono">
              <svg xmlns="http://www.w3.org/2000/svg" width="28" height="28" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round">
                <path d="M9 3h6l4 4v14H5V3z"/>
                <path d="M9 3v4h8"/>
                <path d="M8 13h8"/>
                <path d="M8 17h8"/>
              </svg>
            </div>
            <div class="cartera-card-info">
              <span class="cartera-card-label">GUIAS DE DESPACHO</span>
              <span class="cartera-card-count" id="guiasDespachoCount">0</span>
              <span class="cartera-card-desc">Monto total: <strong id="guiasDespachoMonto">$0</strong></span>
            </div>
            <svg class="cartera-chevron" xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m6 9 6 6 6-6"/></svg>
          </button>
          <div class="cartera-lista guias-card__body" data-guias-body hidden>
            <div class="tabla-header guias-detail-card__header">
              <div>
                <h3 class="tabla-titulo">Detalle de guias de despacho</h3>
                <span class="tabla-subtitulo">Se actualiza al cambiar mes, anio o vendedor.</span>
              </div>
              <span class="tabla-badge" id="guiasDespachoTotalBadge">0 registros</span>
            </div>
            <div class="tabla-wrapper guias-tabla-wrapper">
              <table class="dash-tabla">
                <thead>
                  <tr>
                    <th>Folio</th>
                    <th>Fecha</th>
                    <th>Cod. cliente</th>
                    <th>Cliente / Razon social</th>
                    <th>Vendedor</th>
                    <th style="text-align:right">Monto</th>
                    <th style="text-align:center">Accion</th>
                  </tr>
                </thead>
                <tbody id="tbodyGuiasDespacho">
                </tbody>
              </table>
            </div>
          </div>
        </div>
      </div>
    `;

    anchor.insertAdjacentElement('afterend', section);
    section.querySelector('[data-guias-toggle]')?.addEventListener('click', () => {
      setGuiasDespachoPreview(!guiasDespachoPreviewAbierto);
    });
    setGuiasDespachoPreview(false);
  }

  function mostrarGuias(data) {
    const tbody = document.getElementById('tbodyGuiasDespacho');
    const totalBadge = document.getElementById('guiasDespachoTotalBadge');
    guiasDespachoResumen = data;
    renderGuiasDespachoPreview();
    setGuiasDespachoPreview(guiasDespachoPreviewAbierto);
    if (totalBadge) {
      totalBadge.textContent = `${Number(data.resumen?.total_folios || 0).toLocaleString('es-CL')} registros`;
    }
    const guias = guiasDespachoLista();
    if (!guias.length && tbody) {
      tbody.innerHTML = '<tr class="tabla-empty"><td colspan="6">Sin guías de despacho para el período seleccionado</td></tr>';
    }
  }

  async function abrirDetalleCotizacion(cotNum) {
    const modal = document.getElementById('modalCotizacionDashboard');
    const tbody = document.getElementById('tbodyDetalleCotizacionDashboard');
    const contexto = cotizacionesDetalle;
    if (!modal || !tbody || !cotNum || !contexto || !detalleVigente(contexto)) return;
    cotizacionActiva = cotNum;
    const mostrar = () => detalleVigente(contexto) && cotizacionActiva === cotNum && modal.classList.contains('is-open');
    modal.classList.add('is-open');
    modal.setAttribute('aria-hidden', 'false');
    tbody.replaceChildren();
    try {
      const data = await solicitarLista(contexto, `${apiCotizacionesDashboard()}/detalle/${encodeURIComponent(cotNum)}`, {});
      if (!mostrar()) return;
      const cot = data.cotizacion || {};
      setText('modalCotizacionDashboardTitulo', `Cotización ${cot.CotNum || cotNum}`);
      setText('modalCotizacionDashboardSubtitulo', cot.fecha_formato ? `Emitida el ${cot.fecha_formato}` : 'Detalle de cotización');
      setText('modalCotizacionDashboardCliente', cot.Cliente || cot.cliente || cot.CodAux || '—');
      setText('modalCotizacionDashboardContacto', cot.Contacto || cot.NomCon || '—');
      setText('modalCotizacionDashboardVendedor', cot.VenCod || '—');
      setText('modalCotizacionDashboardEstado', cot.CtEstado || '—');
      setText('modalCotizacionDashboardTotal', formatCLP(cot.CtMonto || 0));
      const detalle = Array.isArray(cot.detalle) ? cot.detalle : [];
      if (!detalle.length) {
        tbody.innerHTML = '<tr class="tabla-empty"><td colspan="8">Sin detalle disponible</td></tr>';
        return;
      }
      tbody.innerHTML = detalle.map(row => `
        <tr>
          <td>${escHtml(row.CtLinea || '—')}</td>
          <td>${escHtml(row.CodProd || '—')}</td>
          <td>${escHtml(row.DetProd || '—')}</td>
          <td style="text-align:right">${Number(row.CtCant || 0).toLocaleString('es-CL')}</td>
          <td style="text-align:right">${formatCLP(row.CtPrecio || 0)}</td>
          <td style="text-align:right">${formatCLP(row.CtSubTotal || 0)}</td>
          <td style="text-align:right">${formatCLP(row.CtTotDesc || 0)}</td>
          <td style="text-align:right">${formatCLP(row.CtTotLinea || 0)}</td>
        </tr>
      `).join('');
    } catch (err) { if (!mostrar()) return;
      console.error('[abrirDetalleCotizacion]', err);
      tbody.innerHTML = '<tr class="tabla-empty"><td colspan="8">No se pudo cargar el detalle</td></tr>';
    }
  }

  // Gráfico
  const MESES_LABEL = ['Ene','Feb','Mar','Abr','May','Jun','Jul','Ago','Sep','Oct','Nov','Dic'];

  function mostrarEvolucion(data, params) {
    setText('graficoTitulo', 'Evolución Mensual — ' + params.anio);
    const labels = data.evolucion.map(e => MESES_LABEL[e.mes - 1]);
    const ventas = data.evolucion.map(e => e.ventas);
    const meta   = data.evolucion.map(e => Number(e.meta_mes ?? e.meta ?? 0));
    const metaOrigen = data.evolucion.map(e => {
      if (e.prorrateada) return 'Meta anual';
      if (e.tipo_meta === 'mensual') return 'Meta mensual específica';
      if (e.tipo_meta === 'anual') return 'Meta anual';
      return 'Meta';
    });
    const canvas = document.getElementById('graficoEvolucion');
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (graficoEvolucion) graficoEvolucion.destroy();
    graficoEvolucion = new Chart(ctx, {
      type:'line',
      data:{ labels, datasets:[
        { label:'Ventas', data:ventas, borderColor:'#00E2A7', backgroundColor:'rgba(0,226,167,0.08)', tension:0.4, fill:true, pointRadius:5, pointHoverRadius:7, borderWidth:2.5 },
        { label:'Meta',   data:meta,   borderColor:'#F5A623', backgroundColor:'transparent', borderDash:[6,4], tension:0, fill:false, pointRadius:0, borderWidth:2 }
      ]},
      options:{
        responsive:true, maintainAspectRatio:false,
        interaction:{ mode:'index', intersect:false },
        plugins:{
          datalabels:{ display:false },
          legend:{ position:'top', labels:{ font:{ family:'Montserrat', size:12 }, usePointStyle:true } },
          tooltip:{
            callbacks:{
              label:ctx2 => {
                const monto = new Intl.NumberFormat('es-CL',{style:'currency',currency:'CLP',maximumFractionDigits:0}).format(ctx2.parsed.y);
                if (ctx2.dataset.label === 'Meta') {
                  return ` ${ctx2.dataset.label}: ${monto} (${metaOrigen[ctx2.dataIndex]})`;
                }
                return ` ${ctx2.dataset.label}: ${monto}`;
              }
            }
          }
        },
        scales:{
          y:{ beginAtZero:true, ticks:{ font:{family:'Open Sans',size:11}, callback: v => new Intl.NumberFormat('es-CL',{notation:'compact',compactDisplay:'short'}).format(v) }, grid:{color:'rgba(0,0,0,0.05)'} },
          x:{ ticks:{font:{family:'Open Sans',size:11}}, grid:{display:false} }
        }
      }
    });
  }

  // ── Tabla vendedores ──────────────────────────────────────────────────────────────────────
  function mostrarVendedores(data) {
    const tbody = document.getElementById('tbodyVendedores');
    if (!tbody) return;
    if (!Array.isArray(data.vendedores) || !data.vendedores.length) {
      renderVendedoresVacios();
      return;
    }
    tbody.innerHTML = data.vendedores.map(v => {
      const totalVentasCobrado = Number(v.totalVentasCobrado || 0);
      const ventaRealLista     = Number(v.ventaRealLista     || 0);
      const pctDescuento       = formatPctDescuento(v.pctDescuento);
      return `
      <tr>
        <td><strong>${escHtml(v.codVendedor)}</strong></td>
        <td>${escHtml(v.nombreVendedor) || '—'}</td>
        <td>${v.totalFolios}</td>
        <td style="text-align:right">${formatCLP(totalVentasCobrado)}</td>
        <td style="text-align:right">${formatCLP(ventaRealLista)}</td>
        <td style="text-align:right">${pctDescuento}</td>
      </tr>`;
    }).join('');
    const totales = data.totales || {};
    const sumVentas = Number(totales.totalVentasCobrado ?? data.vendedores.reduce((s, v) => s + Number(v.totalVentasCobrado || 0), 0));
    const sumLista  = Number(totales.ventaRealLista ?? data.vendedores.reduce((s, v) => s + Number(v.ventaRealLista || 0), 0));
    const descuento = totales.pctDescuento !== undefined && totales.pctDescuento !== null
      ? Number(totales.pctDescuento)
      : (sumLista > 0 ? Math.round((1 - sumVentas / sumLista) * 10000) / 100 : null);
    renderVendedoresFooter(sumVentas, sumLista, descuento);
  }

  // ── Tabla ventas del mes ──────────────────────────────────────────────────────────────────
  function mostrarCompartidasRecibidas(data) {
    ventasCompartidasRecibidas = {
      rows: Array.isArray(data.ventasCompartidasRecibidas) ? data.ventasCompartidasRecibidas : [],
      totales: data.totales || { folios: 0, monto: 0 },
    };
    renderVentasCompartidasRecibidas();
  }

  function mostrarCompartidasEntregadas(data) {
    ventasCompartidasEntregadas = {
      rows: Array.isArray(data.ventasCompartidasEntregadas) ? data.ventasCompartidasEntregadas : [],
      totales: data.totales || { folios: 0, monto: 0 },
    };
    renderVentasCompartidasEntregadas();
  }

  let ventasMesData = [];

  function mostrarVentasMes(data) {
    ventasMesData = data.ventas || [];
    poblarFiltroVendedor(ventasMesData);
    aplicarFiltrosVentasMes();
  }

  function poblarFiltroVendedor(lista) {
    const sel = document.getElementById('filtroVendedorVentas');
    if (!sel) return;
    const codigos = [...new Set(lista.map(v => v.CodVendedor).filter(Boolean))].sort();
    const actual = filtroVendedorActivo;
    sel.innerHTML = '<option value="">Todos los vendedores</option>' +
      codigos.map(c => `<option value="${c}"${c === actual ? ' selected' : ''}>${c}</option>`).join('');
    if (actual && !codigos.includes(actual)) filtroVendedorActivo = '';
  }

  function aplicarFiltrosVentasMes() {
    const q        = (document.getElementById('busquedaVentas')?.value || '').toLowerCase();
    const vendedor = filtroVendedorActivo;
    const tipos    = tiposActivos;
    const lista = ventasMesData.filter(v => {
      if (q && !String(v.Folio||'').toLowerCase().includes(q) && !String(v.cliente||'').toLowerCase().includes(q) && !String(v.CodAux||'').toLowerCase().includes(q)) return false;
      if (vendedor && v.CodVendedor !== vendedor) return false;
      if (v.Tipo && !tipos.has(v.Tipo)) return false;
      return true;
    });
    renderVentasMes(lista);
  }

  function renderVentasMes(lista) {
    const tbody = document.getElementById('tbodyVentasMes');
    if (!tbody) return;
    setText('totalVentasMes', `${lista.length.toLocaleString('es-CL')} registros`);
    if (!lista.length) { tbody.innerHTML = '<tr class="tabla-empty"><td colspan="8">Sin registros</td></tr>'; return; }
    tbody.innerHTML = lista.map(v => {
      const pctDescRedondeado = v.pct_descuento > 0 ? Math.round(Number(v.pct_descuento)) : 0;
      const pctDesc      = formatPctDescuento(v.pct_descuento ?? v.pctDescuento ?? v.dcto ?? v.Dcto ?? (pctDescRedondeado || null));
      const montoMostrar = v.es_compartido && v.monto_asignado != null ? v.monto_asignado : v.monto;
      const totLineaReal = Number(v.TotLineaReal || 0);
      const cliente      = v.cliente || v.CodAux || '—';
      const badgeComp    = v.es_compartido
        ? `<span style="font-size:.7rem;background:#00E2A7;color:#000;border-radius:4px;padding:1px 5px;margin-left:4px">Compartido ${v.porcentaje_asignado?v.porcentaje_asignado+'%':''}</span>`
        : '';
      return `<tr data-folio="${v.Folio}">
        <td><strong>${escHtml(v.Folio) || '—'}</strong>${badgeComp}</td>
        <td>${escHtml(v.fecha_formato) || '—'}</td>
        <td>${escHtml(cliente) || '—'}</td>
        <td>${escHtml(v.CodVendedor) || '—'}</td>
        <td style="text-align:right">${formatCLP(montoMostrar)}</td>
        <td style="text-align:right">${formatCLP(totLineaReal)}</td>
        <td style="text-align:right">${pctDesc}</td>
        <td style="text-align:center">
          <button class="btn-detalle" data-folio="${v.Folio}" title="Ver detalle">
            <svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M2 12s3-7 10-7 10 7 10 7-3 7-10 7-10-7-10-7Z"/><circle cx="12" cy="12" r="3"/></svg>
          </button>
        </td>
      </tr>`;
    }).join('');
    tbody.querySelectorAll('.btn-detalle').forEach(btn =>
      btn.addEventListener('click', () => abrirDetalle(btn.dataset.folio))
    );
  }

  // ── Modal detalle folio ───────────────────────────────────────────────────────────────────
  async function abrirDetalle(folio) {
    const overlay = document.getElementById('modalOverlay');
    const tbody   = document.getElementById('modalTbody');
    if (!overlay || !tbody) return;
    setText('modalTitulo', `Folio N° ${folio}`);
    const venta = ventasMesData.find(v => String(v.Folio) === String(folio));
    setText('modalSubtitulo', venta ? `${venta.cliente||''} • ${venta.fecha_formato||''}` : '');
    setText('modalTotalValor', '—');
    tbody.replaceChildren();
    overlay.classList.add('modal-overlay--visible');
    overlay.setAttribute('aria-hidden','false');
    document.body.style.overflow = 'hidden';
    try {
      const {response: res, data} = await guard.json(`/api/ventas/detalle/${folio}`, { headers:{ Authorization:`Bearer ${token()}` } });
      if (!res.ok || !data.ok) { tbody.innerHTML = '<tr><td colspan="8" style="text-align:center;color:var(--color-danger)">⚠️ Error</td></tr>'; return; }
      if (!data.detalle?.length) { tbody.innerHTML = '<tr><td colspan="8" style="text-align:center">Sin líneas</td></tr>'; return; }
      const d0 = data.detalle[0] || {};
      setText('modalSubtitulo', venta
        ? `${venta.cliente || ''} • ${venta.fecha_formato || ''} • Cód. Cliente: ${d0.CodAux || '—'} • CanCod: ${d0.CanCod || '—'}`
        : `Cód. Cliente: ${d0.CodAux || '—'} • CanCod: ${d0.CanCod || '—'}`);
      const total = data.detalle.reduce((s,l)=>s+(Number(l.neto_total ?? l.TotLinea ?? 0)||0),0);
      tbody.innerHTML = data.detalle.map(l=>`
        <tr>
          <td><code>${escHtml(l.CodProd) || '—'}</code></td>
          <td>${escHtml(l.DesProd) || '—'}</td>
          <td style="text-align:center">${l.CantFacturada ?? '—'}</td>
          <td style="text-align:right">${formatCLP(l.precio_real)}</td>
          <td style="text-align:right">${formatCLP(l.precio_vta ?? l.PrecioVta)}</td>
          <td style="text-align:right">${formatCLP(l.neto_real)}</td>
          <td style="text-align:right"><strong>${formatCLP(l.neto_total ?? l.TotLinea)}</strong></td>
          <td style="text-align:right">${formatPctDescuento(l.dcto ?? l.Dcto)}</td>
        </tr>`).join('');
      setText('modalTotalValor', formatCLP(total));
    } catch (err) { if (guard.isLeaving() || err.name === 'AbortError') return; console.error('[abrirDetalle]',err); tbody.innerHTML = '<tr><td colspan="8" style="text-align:center;color:var(--color-danger)">&#x26A0;&#xFE0F; Error</td></tr>'; }
  }

  function cerrarModal() {
    const overlay = document.getElementById('modalOverlay');
    if (!overlay) return;
    overlay.classList.remove('modal-overlay--visible');
    overlay.setAttribute('aria-hidden','true');
    document.body.style.overflow = '';
  }

  // ── CARTERA DE CLIENTES ───────────────────────────────────────────────────────────────────
  function mostrarCartera(data, filtros) {
    carteraDetalle = nuevoContextoDetalle(filtros);
    const total      = data.TotalClientes      ?? data.totalClientes      ?? null;
    const activos    = data.ClientesActivos    ?? data.clientesActivos    ?? null;
    const inactivos  = data.ClientesInactivos  ?? data.clientesInactivos  ?? null;
    const nuevos     = data.ClientesNuevos     ?? data.clientesNuevos     ?? null;
    const recuperados= data.ClientesRecuperados?? data.clientesRecuperados?? null;
    actualizarTextoCartera(data.DiasInactividad, data.DiasRecuperacion);

    setText('countTotal',      total       !== null ? String(total)       : '—');
    setText('countActivo',     activos     !== null ? String(activos)     : '—');
    setText('countInactivo',   inactivos   !== null ? String(inactivos)   : '—');
    setText('countNuevo',      nuevos      !== null ? String(nuevos)      : '—');
    setText('countRecuperado', recuperados !== null ? String(recuperados) : '—');

    setText('countActivoMes', String(data.ClientesActivosMesActual ?? 0));
    Object.keys(CARTERA_KEY).forEach(tipo => {
      const lista = document.getElementById(`lista${capitalize(tipo)}`);
      if (lista && !lista.hidden) void cargarListaCartera(tipo);
    });
  }

  const CARTERA_KEY = {
    total:      'total',
    activo:     'activos',
    inactivo:   'inactivos',
    nuevo:      'nuevos',
    recuperado: 'recuperados',
    activomes:  'activosMesActual'
  };
  const CARTERA_VACIO = {
    total:      'Sin clientes en cartera',
    activo:     'Sin clientes activos',
    inactivo:   'Sin clientes inactivos',
    nuevo:      'Sin clientes nuevos este mes',
    recuperado: 'Sin clientes recuperados',
    activomes:  'Sin clientes activos este mes'
  };

  async function cargarListaCartera(tipo) {
    const contexto = carteraDetalle;
    const tbody = document.getElementById(`tbody${capitalize(tipo)}`);
    if (!tbody || !contexto || !detalleVigente(contexto)) return;
    if (contexto.datos) return renderCartaTipo(tipo);
    prepararListado(tbody);
    try {
      const data = await solicitarLista(contexto, API_CART);
      if (detalleVigente(contexto)) {
        contexto.datos = data;
        renderCartaTipo(tipo);
      }
    } catch (error) {
      if (detalleVigente(contexto)) estadoListado(tbody, 5, error.message, () => cargarListaCartera(tipo));
    } finally {
      if (detalleVigente(contexto)) tbody.removeAttribute('aria-busy');
    }
  }

  function renderCartaTipo(tipo) {
    if (!carteraDetalle?.datos || !detalleVigente(carteraDetalle)) return;
    const sufijo = capitalize(tipo);
    const q = (document.getElementById(`busqueda${sufijo}`)?.value || '').toLowerCase();
    const fuente = carteraDetalle.datos[CARTERA_KEY[tipo]] || [];
    const lista = q
      ? fuente.filter(c =>
          (c.CodAux  || '').toLowerCase().includes(q) ||
          (c.NomAux  || '').toLowerCase().includes(q) ||
          (c.EMail   || '').toLowerCase().includes(q) ||
          (c.FONAUX1 || '').toLowerCase().includes(q) ||
          (c.FonAux2 || '').toLowerCase().includes(q))
      : fuente;

    renderTablaCartera(`tbody${sufijo}`, lista, CARTERA_VACIO[tipo], tipo);
  }

  function mostrarPuntajeConcurso(data, params) {
    const card = document.getElementById('kpiConcursoCard');
    const visible = data.visible === true || data.activo === true;
    const historyPanel = document.getElementById('kpiConcursoHistorialPanel');
    if (historyPanel) historyPanel.hidden = !visible;
    if (card) {
      card.hidden = !visible;
      card.dataset.futuro = String(data.estadoMes === 'PRÓXIMO');
      const personal = document.getElementById('kpiConcursoToggle');
      if (personal) personal.disabled = data.estadoMes === 'PRÓXIMO';
    }
    setText('kpiConcursoPeriodo', `${MESES_NOMBRE[params.mes - 1]} ${params.anio}`);
    setText('kpiConcursoPuntos', Number(data.puntosMes ?? data.puntos ?? 0).toLocaleString('es-CL', { maximumFractionDigits: 2 }));
    renderDetalleConcurso(data);
  }

  function renderDetalleConcurso(data) {
    const desglose = document.getElementById('kpiConcursoDesglose');
    const historial = document.getElementById('kpiConcursoHistorial');
    if (!desglose || !historial) return;
    const formatPoints = value => Number(value || 0).toLocaleString('es-CL', { maximumFractionDigits: 2 });

    const puntosProductos = data?.productosPuntos == null ? 0 : Number(data.productosPuntos || 0);
    const filas = [
      ['Meta', data?.puntosMeta],
      ['Clientes nuevos', data?.puntosNuevos],
      ['Clientes recuperados', data?.puntosRecuperados],
      ['Productos / otras reglas', puntosProductos],
      [data?.resultadoRevisado ? 'Total del mes · Resultado revisado' : 'Total del mes', data?.puntosMes ?? data?.puntos],
    ];

    desglose.innerHTML = filas.map(([label, value]) => `
      <div class="kpi-concurso-row">
        <span>${escHtml(label)}</span>
        <strong>${formatPoints(value)} pts</strong>
      </div>
    `).join('');

    const meses = Array.isArray(data?.historialConcurso) ? data.historialConcurso : [];
    historial.innerHTML = [10, 11, 12].map(mes => {
      const item = meses.find(row => Number(row.mes) === mes);
      const closed = item?.cerrado === true && item?.clickeable === true;
      const tag = closed ? 'button' : 'div';
      const hint = closed ? 'Ver resultados oficiales' : item?.estado === 'EN CURSO' ? 'Ranking disponible al cierre' : 'Próximo mes del Concurso';
      return `<${tag} class="concurso-mes${item?.actual ? ' concurso-mes--actual' : ''}${closed ? ' concurso-mes--cerrado' : ''}" title="${hint}" ${closed ? `type="button" data-ranking-mes="${mes}"` : ''}>
        <span class="concurso-mes-nombre">${escHtml(MESES_NOMBRE[mes - 1])}</span>
        <strong>${item?.puntos == null ? '—' : `${formatPoints(item.puntos)} pts`}</strong>
        <span class="concurso-mes-estado">${escHtml(item?.estado || '')}</span>
      </${tag}>`;
    }).join('');
    historial.onclick = event => {
      const button = event.target.closest('[data-ranking-mes]');
      if (button) abrirRankingConcurso(Number(button.dataset.rankingMes));
    };
  }

  async function abrirRankingConcurso(mes) {
    let dialog = document.getElementById('concursoRankingDialog');
    if (!dialog) {
      dialog = document.createElement('dialog');
      dialog.id = 'concursoRankingDialog';
      dialog.className = 'concurso-ranking-dialog';
      dialog.setAttribute('aria-labelledby', 'concursoRankingTitulo');
      dialog.innerHTML = `<header class="concurso-ranking-header"><div><span>Resultados oficiales</span><h2 id="concursoRankingTitulo"></h2><small>CERRADO</small></div><button type="button" aria-label="Cerrar resultados">×</button></header><div class="concurso-ranking-body" aria-live="polite"></div>`;
      dialog.querySelector('button').onclick = () => dialog.close();
      dialog.addEventListener('click', event => { if (event.target === dialog) dialog.close(); });
      document.body.appendChild(dialog);
    }
    dialog.querySelector('h2').textContent = `${MESES_NOMBRE[mes - 1]} 2026`;
    dialog.dataset.mes = String(mes);
    const body = dialog.querySelector('.concurso-ranking-body');
    body.replaceChildren();
    if (!dialog.open) dialog.showModal();
    try {
      const {response: res, data} = await guard.json(`${API}/concurso-ranking?${new URLSearchParams({ anio: '2026', mes })}`, { headers: { Authorization: `Bearer ${token()}` } });
      if (dialog.dataset.mes !== String(mes)) return;
      if (!res.ok || !data.ok) throw new Error(data.error || 'No se pudieron cargar los resultados.');
      body.innerHTML = data.tramos.map(group => `<section class="concurso-ranking-grupo"><h3>${group.tramo === 'SIN META' ? 'Sin meta' : `Tramo ${escHtml(group.tramo)}`}</h3>
        <table><thead><tr><th scope="col">Vendedor</th><th scope="col">Tramo</th><th scope="col">Total mes</th></tr></thead><tbody>${group.vendedores.length ? group.vendedores.map(row => `<tr><td>${escHtml(row.vendedor)}</td><td>${escHtml(row.tramo)}</td><td>${Number(row.totalMes).toLocaleString('es-CL', { maximumFractionDigits: 2 })}</td></tr>`).join('') : '<tr><td colspan="3">Sin vendedores en este tramo.</td></tr>'}</tbody></table></section>`).join('');
    } catch (error) { if (guard.isLeaving() || error.name === 'AbortError') return;
      if (dialog.dataset.mes !== String(mes)) return;
      body.innerHTML = `<p role="alert">${escHtml(error.message || 'No se pudieron cargar los resultados.')}</p>`;
    }
  }

  function initConcursoCard() {
    const card = document.getElementById('kpiConcursoCard');
    const toggle = document.getElementById('kpiConcursoToggle');
    const detalle = document.getElementById('kpiConcursoDetalle');
    if (!card || !toggle || !detalle || toggle.dataset.bound === '1') return;
    const setLoading = (loading) => {
      card.classList.toggle('is-loading', loading);
      card.setAttribute('aria-busy', String(loading));
      toggle.disabled = loading || card.dataset.futuro === 'true';
    };
    toggle.addEventListener('click', async () => {
      if (card.hidden || !window.ConcursoDetalleModal) return;
      try {
        setLoading(true);
        await window.ConcursoDetalleModal.openFromEndpoint({
          apiBase: '/api/dashboard/concurso-detalle',
          params: getParams(),
          sinTextoCarga: true,
        });
      } catch (error) { if (guard.isLeaving() || error.name === 'AbortError') return;
        console.error('[ConcursoDetalleModal]', error);
        mostrarEstadoDashboard(error.message || 'No se pudo abrir el detalle del concurso.', 'error');
      } finally {
        if (!guard.isLeaving()) setLoading(false);
      }
    });
    toggle.dataset.bound = '1';
  }

  function detalleRecuperado(c) {
    const diasSinComprar = Number(c.DiasSinComprar ?? c.DiasInactividadPrevia);
    if (!Number.isFinite(diasSinComprar) || diasSinComprar <= 0) return '';
    return `<small class="cartera-detalle">${diasSinComprar.toLocaleString('es-CL')} días sin comprar</small>`;
  }

  function renderTablaCartera(tbodyId, lista, mensajeVacio, tipo = '') {
    const tbody = document.getElementById(tbodyId);
    if (!tbody) return;
    if (!lista.length) {
      tbody.innerHTML = `<tr class="tabla-empty"><td colspan="5">${mensajeVacio}</td></tr>`;
      return;
    }
    tbody.innerHTML = lista.map(c => {
      const codigoHtml = renderDatoTexto(c.CodAux);
      const nombreHtml = tipo === 'recuperado'
        ? `${renderDatoTexto(c.NomAux)}${detalleRecuperado(c)}`
        : renderDatoTexto(c.NomAux);
      const tel1Html = renderDatoEnlace(c.FONAUX1, 'tel');
      const tel2Html = renderDatoEnlace(c.FonAux2, 'tel');
      const emailHtml = renderDatoEnlace(c.EMail, 'email');
      return `<tr>
          <td><code>${codigoHtml}</code></td>
          <td>${nombreHtml}</td>
          <td>${tel1Html}</td>
          <td>${tel2Html}</td>
          <td>${emailHtml}</td>
        </tr>`;
    }).join('');
  }

  function capitalize(s) {
    if (s === 'activomes') return 'ActivoMes';
    return s ? s.charAt(0).toUpperCase() + s.slice(1) : '';
  }

  function initCarteraCards() {
    document.querySelectorAll('.cartera-card-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        const tipo  = btn.dataset.tipo;
        const lista = document.getElementById(`lista${capitalize(tipo)}`);
        if (!lista) return;
        const abierto = !lista.hidden;
        if (abierto) {
          lista.hidden = true;
          btn.setAttribute('aria-expanded', 'false');
          btn.closest('.cartera-card').classList.remove('cartera-card--abierta');
        } else {
          lista.hidden = false;
          btn.setAttribute('aria-expanded', 'true');
          btn.closest('.cartera-card').classList.add('cartera-card--abierta');
          void cargarListaCartera(tipo);
        }
      });
    });

    const busquedas = [
      ['busquedaTotal',      'total'],
      ['busquedaActivo',     'activo'],
      ['busquedaInactivo',   'inactivo'],
      ['busquedaNuevo',      'nuevo'],
      ['busquedaRecuperado', 'recuperado'],
      ['busquedaActivoMes',  'activomes']
    ];
    busquedas.forEach(([id, tipo]) => {
      const el = document.getElementById(id);
      if (el) el.addEventListener('input', () => renderCartaTipo(tipo));
    });
  }

  // Gráfico
  const COLORES_TORTA = ['#00E2A7','#4ECDC4','#45B7D1','#96CEB4','#F5A623','#DDA0DD','#F06543','#00B4D8'];

  function renderGraficoClientesLeyenda(datos) {
    const tbody = document.getElementById('tbodyGraficoClientesDistribucionLeyenda');
    const panel = document.getElementById('graficoClientesDistribucionLeyenda');
    if (!tbody || !panel) return;

    if (!datos || !datos.length) {
      tbody.innerHTML = '';
      panel.hidden = true;
      return;
    }

    const total = datos.reduce((s, item) => s + (Number(item.valor) || 0), 0);
    tbody.innerHTML = datos.map(item => {
      const valor = Number(item.valor) || 0;
      const pct = total > 0 ? (valor / total) * 100 : 0;
      return `
        <tr class="grafico-categoria-leyenda-item">
          <td class="grafico-categoria-leyenda-nombre">
            <span class="grafico-categoria-swatch" style="background:${escHtml(item.color)}"></span>
            <span title="${escHtml(item.label)}">${escHtml(item.label)}</span>
          </td>
          <td class="grafico-categoria-leyenda-valor">${formatCLP(valor)}</td>
          <td class="grafico-categoria-leyenda-pct">${pct.toFixed(1)}%</td>
        </tr>`;
    }).join('');
    panel.hidden = false;
  }

  function renderGraficoClientesDistribucion(datos) {
    const canvas = document.getElementById('graficoClientesDistribucion');
    const panel = document.getElementById('graficoClientesDistribucionLeyenda');
    if (!canvas) return;
    const ctx = canvas.getContext('2d');
    if (graficoClientesDistribucion) graficoClientesDistribucion.destroy();
    if (!datos || !datos.length) {
      canvas.hidden = true;
      if (panel) panel.hidden = true;
      renderGraficoClientesLeyenda([]);
      return;
    }
    canvas.hidden = false;
    renderGraficoClientesLeyenda(datos);
    graficoClientesDistribucion = new Chart(ctx, {
      type: 'doughnut',
      data: {
        labels: datos.map(d => d.label),
        datasets: [{ data: datos.map(d => d.valor), backgroundColor: datos.map(d => d.color), borderWidth: datos.map(d => d.valor > 0 ? 3 : 1), borderColor: datos.map(d => d.valor > 0 ? '#222' : '#fff') }]
      },
      options: {
        responsive: true, maintainAspectRatio: false,
        plugins: {
          datalabels: {
            display: (ctx2) => { const total = ctx2.dataset.data.reduce((s, v) => s + (v || 0), 0); const pct = total > 0 ? (ctx2.dataset.data[ctx2.dataIndex] || 0) / total * 100 : 0; return pct >= 3; },
            color: '#fff', font: { family: 'Montserrat', size: 11, weight: '700' },
            formatter: (value, ctx2) => { const total = ctx2.dataset.data.reduce((s, v) => s + (v || 0), 0); if (!total) return ''; return ((value / total) * 100).toFixed(1) + '%'; }
          },
          legend: { display: false },
          tooltip: { callbacks: { label: (ctx2) => { const total = ctx2.dataset.data.reduce((sum, v) => sum + (v || 0), 0); const pct = total > 0 ? ((ctx2.parsed / total) * 100).toFixed(1) : '0.0'; return ` ${ctx2.label}: ${ctx2.parsed.toLocaleString('es-CL')}  (${pct}%)`; } } }
        },
        cutout: '55%'
      }
    });
  }

  function mostrarCategorias(data) {
    const tabsEl = document.getElementById('tortaVendedorTabs');
    if (!data.vendedores.length) {
      if (tabsEl) tabsEl.style.display = 'none';
      renderGraficoClientesDistribucion([]);
      return;
    }
    const vendedores = data.vendedores;
    const todasLasCategorias = data.todasLasCategorias || [];
    const aggMap = {};
    for (const v of vendedores) { for (const c of v.categorias) { aggMap[c.categoria] = (aggMap[c.categoria] || 0) + c.total; } }
    const maestro = Object.entries(aggMap)
      .sort((a, b) => b[1] - a[1])
      .map(([label], i) => ({ label, color: COLORES_TORTA[i % COLORES_TORTA.length] }));
    function padear(categorias) {
      const mapa = Object.fromEntries(categorias.map(c => [c.categoria, Number(c.total || 0)]));
      return maestro
        .map(m => ({ label: m.label, valor: mapa[m.label] || 0, color: m.color }))
        .filter(item => Number(item.valor) > 0);
    }
    const datosTotal = maestro
      .map(m => ({ label: m.label, valor: aggMap[m.label] || 0, color: m.color }))
      .filter(item => Number(item.valor) > 0);
    if (vendedores.length === 1) {
      if (tabsEl) tabsEl.style.display = 'none';
      renderGraficoClientesDistribucion(padear(vendedores[0].categorias || []));
    } else {
      if (tabsEl) {
        tabsEl.style.display = 'flex';
        const tabTodos = `<button class="torta-tab torta-tab--activo" data-idx="-1">Todos</button>`;
        const tabsVendedores = vendedores.map((v, i) => `<button class="torta-tab" data-idx="${i}">${v.codVendedor}</button>`).join('');
        tabsEl.innerHTML = tabTodos + tabsVendedores;
        tabsEl.querySelectorAll('.torta-tab').forEach(btn => {
          btn.addEventListener('click', () => {
            tabsEl.querySelectorAll('.torta-tab').forEach(b => b.classList.remove('torta-tab--activo'));
            btn.classList.add('torta-tab--activo');
            const idx = Number(btn.dataset.idx);
            renderGraficoClientesDistribucion(idx === -1 ? datosTotal : padear(vendedores[idx].categorias || []));
          });
        });
      }
      renderGraficoClientesDistribucion(datosTotal);
    }
  }

  // ── Clientes por vendedor ─────────────────────────────────────────────────────────────────
  function mostrarClientesResumen(data) {
    const tbody = document.getElementById('tbodyClientesResumen');
    if (!tbody) return;
    if (!data.clientes.length) {
      tbody.innerHTML = '<tr class="tabla-empty"><td colspan="4">Sin datos</td></tr>'; return;
    }
    tbody.innerHTML = data.clientes.map(c => `<tr>
        <td><strong>${escHtml(c.codVendedor)}</strong></td>
        <td style="text-align:right">${c.totalClientesHist.toLocaleString('es-CL')}</td>
        <td style="text-align:right">${c.totalClientesPeriodo.toLocaleString('es-CL')}</td>
      </tr>`).join('');
    const tfoot = document.getElementById('tfootClientesResumen');
    if (tfoot) {
      const totalPeriodo = data.clientes.reduce((s, c) => s + (c.totalClientesPeriodo || 0), 0);
      tfoot.innerHTML = `<tr><td><strong>Total</strong></td><td></td><td style="text-align:right"><strong>${totalPeriodo.toLocaleString('es-CL')}</strong></td></tr>`;
    }
  }

  const secciones = [];
  const seccionesIngreso = new Set(['resumen', 'guias', 'concurso', 'evolucion']);
  let cargaOverlay;
  let loteActual;
  let ocultarProgreso;
  let sesionActual;
  const etiquetaPeriodo = ({mes, anio}) => `${MESES_NOMBRE[mes - 1]} ${anio}`;

  function mostrarCargaInicial() {
    cargaOverlay = document.createElement('div');
    cargaOverlay.id = 'cargaOverlay';
    cargaOverlay.className = 'carga-overlay';
    cargaOverlay.setAttribute('role', 'status');
    cargaOverlay.setAttribute('aria-label', 'Cargando datos iniciales del Dashboard');
    cargaOverlay.innerHTML = `
      <div class="carga-ring" aria-hidden="true">
        <svg viewBox="0 0 72 72">
          <circle class="carga-track" cx="36" cy="36" r="27"/>
          <circle class="carga-arc" cx="36" cy="36" r="27"/>
        </svg>
        <div class="carga-dot"></div>
      </div>`;
    document.body.appendChild(cargaOverlay);
    cargaOverlay.offsetHeight;
    cargaOverlay.classList.add('carga-overlay--visible');
  }

  function ocultarCargaInicial() {
    cargaOverlay?.remove();
    cargaOverlay = null;
  }

  function registrarSecciones() {
    const mes = contexto => contexto.ventas;
    const cartera = contexto => contexto.cartera;
    const periodoFolio = contexto => contexto.muestras;
    const soloAnio = ({ventas}) => ({anio:ventas.anio});
    const cotizaciones = ({ventas, muestras, hoy}) => {
      if (apiCotizacionesDashboard() !== API_COT) return ventas;
      const {mes, anio} = muestras;
      const prefijo = `${anio}-${String(mes).padStart(2, '0')}`;
      const ultimoDia = new Date(Date.UTC(anio, mes, 0)).getUTCDate();
      return {desde:`${prefijo}-01`, hasta:prefijo === hoy.slice(0, 7) ? hoy : `${prefijo}-${ultimoDia}`};
    };
    const configuracion = [
      {id:'resumen', titulo:'Indicadores de ventas', ancla:'#kpiTotalVentas', ruta:API+'/resumen', filtros:mes, render:mostrarResumen,
        datos:'#kpiTotalVentas, #kpiMeta, #kpiDescuento, #kpiProgresoPct, #progresoFill'},
      {id:'guias', titulo:'Guías de despacho', ancla:'#seccionGuiasDespachoDashboard', primeroEn:'#kpiTotalGuias', ruta:API+'/guias-despacho', filtros:cartera, render:mostrarGuias,
        datos:'#kpiTotalGuias, #guiasDespachoBadge, #seccionGuiasDespachoDashboard > :not(.dashboard-seccion-estado, .cartera-header)',
        vacia:data=>!data.guias?.length},
      {id:'muestras', titulo:'Muestras', ancla:'#seccionMuestrasVentas', filtros:periodoFolio,
        consultar:window.VentasMuestras?.cargar, vacia:data=>!data.mes?.folios && !data.historico?.folios && !data.comparativo?.some(fila=>fila.meses.some(Boolean))},
      {id:'evolucion', titulo:'Evolución mensual', ancla:'#graficoEvolucion', ruta:API+'/evolucion', filtros:soloAnio, render:mostrarEvolucion,
        datos:'#graficoEvolucion', vacia:data=>!data.evolucion?.length},
      {id:'categorias', titulo:'Distribución por Categoría', ancla:'#graficoClientesDistribucion', ruta:API+'/categorias-vendedor', filtros:mes, render:mostrarCategorias,
        datos:'#graficoClientesDistribucion, #tortaVendedorTabs, #graficoClientesDistribucionLeyenda', vacia:data=>!data.vendedores?.some(v=>v.categorias?.length)},
      {id:'concurso', titulo:'Concurso de Ventas', ancla:'#kpiConcursoCard', ruta:API+'/concurso-puntaje',
        filtros:({ventas})=>({...ventas,historial:'1'}), render:mostrarPuntajeConcurso,
        datos:'#kpiConcursoCard', aplica:({anio,mes})=>anio===2026 && mes>=10, vacia:data=>!data.visible && !data.activo},
      {id:'cotizaciones', titulo:'Cotizaciones', ancla:'#seccionCotizacionesDashboard', ruta:()=>apiCotizacionesDashboard()+'/indicadores',
        filtros:cotizaciones, render:mostrarCotizaciones,
        datos:'#cotizacionesMesCount, #cotizacionesMesMonto, #cotizacionesTotalCount, #cotizacionesTotalMonto, [data-cot-body]',
        vacia:data=>!Number(data.mes?.totalCotizaciones) && !Number(data.total?.totalCotizaciones)},
      {id:'cartera', titulo:'Cartera de Clientes', ancla:'#seccionCartera, #countTotal', ruta:API_CART+'/indicadores', filtros:cartera, render:mostrarCartera,
        datos:'.cartera-seccion .cartera-cards', vacia:data=>!(data.TotalClientes ?? data.totalClientes) && !(data.ClientesRecuperados ?? data.clientesRecuperados)},
      {id:'vendedores', titulo:'Ventas por Vendedor', ancla:'#tbodyVendedores', ruta:API+'/vendedores', filtros:mes, render:mostrarVendedores,
        datos:'#tbodyVendedores, #tfootVendedores', vacia:data=>!data.vendedores?.length},
      {id:'recibidas', titulo:'Ventas Compartidas Recibidas', ancla:'#tbodyVentasCompartidasRecibidas', ruta:API+'/ventas-compartidas-resumen', filtros:mes,
        render:mostrarCompartidasRecibidas, datos:'#tbodyVentasCompartidasRecibidas, #tfootVentasCompartidasRecibidas, #badgeVentasCompartidasRecibidas',
        vacia:data=>!data.ventasCompartidasRecibidas?.length},
      {id:'entregadas', titulo:'Ventas Compartidas Entregadas', ancla:'#seccionCompartidasEntregadas', ruta:API+'/ventas-compartidas-entregadas-resumen', filtros:mes,
        render:mostrarCompartidasEntregadas, datos:'#seccionCompartidasEntregadas', vacia:data=>!data.ventasCompartidasEntregadas?.length},
      {id:'ventas', titulo:'Ventas del Mes', ancla:'#tbodyVentasMes', ruta:API+'/ventas-mes', filtros:({ventas})=>({...ventas,include_compartidas:'1'}),
        render:mostrarVentasMes, datos:'#tbodyVentasMes, #totalVentasMes', vacia:data=>!data.ventas?.length},
      {id:'clientes', titulo:'Clientes por vendedor', ancla:'#tbodyClientesResumen', ruta:API+'/clientes-resumen', filtros:mes,
        render:mostrarClientesResumen, datos:'#tbodyClientesResumen, #tfootClientesResumen', vacia:data=>!data.clientes?.length},
    ];
    for (const config of configuracion) {
      const nodo = document.querySelector(config.ancla);
      if (!nodo || (config.id === 'muestras' && !config.consultar)
          || (config.id === 'entregadas' && !codigosCoordinadorUsuario().length && !usuarioSesion?.is_admin)) continue;
      const ancla = nodo.closest('section, .tabla-seccion, .kpis-grid') || nodo.closest('table')?.parentElement || nodo;
      const estado = document.createElement('div');
      estado.className = 'dashboard-seccion-estado';
      estado.dataset.dashboardSeccion = config.id;
      estado.hidden = true;
      const texto = document.createElement('span');
      texto.setAttribute('role', 'status');
      const reintentar = document.createElement('button');
      reintentar.type = 'button';
      reintentar.className = 'btn-buscar';
      reintentar.textContent = 'Reintentar';
      reintentar.setAttribute('aria-label', `Reintentar ${config.titulo}`);
      estado.append(texto, reintentar);
      if (ancla.matches('.kpis-grid') || config.id === 'entregadas') ancla.before(estado);
      else ancla.prepend(estado);
      reintentar.addEventListener('click', () => actualizarDashboard({reintento:config.id}));
      const posicion = (config.primeroEn && document.querySelector(config.primeroEn)) || nodo;
      secciones.push({...config, posicion, estado, texto, reintentar, contenidos:config.datos ? [...document.querySelectorAll(config.datos)] : []});
    }
    secciones.sort((a, b) => {
      const orden = a.posicion.compareDocumentPosition(b.posicion);
      return orden & Node.DOCUMENT_POSITION_PRECEDING ? 1 : orden & Node.DOCUMENT_POSITION_FOLLOWING ? -1 : 0;
    });
    secciones.forEach((seccion, prioridad) => { seccion.prioridad = prioridad; });
  }

  function actualizarProgreso() {
    if (cargaOverlay && !secciones.some(seccion=>seccionesIngreso.has(seccion.id) && seccion.fase==='cargando')) {
      ocultarCargaInicial();
    }
    const progreso = document.getElementById('dashboardProgreso');
    if (!progreso || !loteActual) return;
    const {secciones:seccionesDelLote, inicial} = loteActual;
    const pendientes = seccionesDelLote.filter(seccion=>seccion.fase === 'cargando').length;
    const fallos = secciones.filter(seccion=>seccion.fase === 'error').length;
    const porcentaje = Math.floor(100 * (seccionesDelLote.length - pendientes) / seccionesDelLote.length);
    const texto = progreso.querySelector('[role="status"]');
    const barra = progreso.querySelector('progress');
    clearTimeout(ocultarProgreso);
    progreso.hidden = false;
    progreso.dataset.fase = pendientes ? 'cargando' : fallos ? 'error' : 'lista';
    barra.value = porcentaje;
    texto.textContent = pendientes
      ? `${inicial ? 'Cargando' : 'Actualizando'} datos del Dashboard... ${porcentaje}%`
      : fallos ? `Carga finalizada con incidencias · ${fallos} ${fallos === 1 ? 'sección requiere' : 'secciones requieren'} reintento.`
        : 'Datos actualizados · 100%.';
    if (!pendientes) ocultarProgreso = setTimeout(() => { progreso.hidden = true; }, fallos ? 6000 : 3000);
  }

  function mostrarSalidaDashboard() {
    window.GICOTEXLecturas?.suspender();
    ocultarCargaInicial();
    clearTimeout(ocultarProgreso);
    const progreso = document.getElementById('dashboardProgreso');
    const salida = document.getElementById('dashboardSalida');
    if (progreso) progreso.hidden = true;
    if (salida) salida.textContent = 'Abriendo menú seleccionado... Esperando respuesta del servidor.';
  }

  function mostrarEstadoSeccion(seccion, fase, mensaje = '') {
    seccion.fase = fase;
    seccion.mensaje = mensaje;
    seccion.estado.dataset.fase = fase;
    seccion.texto.textContent = `${seccion.titulo} · ${seccion.periodo}${mensaje ? ' · ' + mensaje : ''}`;
    seccion.reintentar.hidden = fase !== 'error';
    seccion.estado.hidden = fase === 'omitida' || ((fase === 'lista' || fase === 'cargando') && !seccion.indicarPeriodo);
    for (const contenido of seccion.contenidos) {
      const pendiente = fase === 'cargando' || fase === 'error';
      contenido.classList.toggle('dashboard-datos-pendientes', pendiente);
      contenido.inert = pendiente;
    }
  }

  async function cargarSeccion(seccion, filtros, controller) {
    const {signal} = controller;
    try {
      let data;
      if (seccion.consultar) {
        data = await seccion.consultar(filtros, signal, seccion.prioridad);
      } else {
        const ruta = typeof seccion.ruta === 'function' ? seccion.ruta() : seccion.ruta;
        const resultado = await guard.json(`${ruta}?${new URLSearchParams(filtros)}`,
          {signal, headers:{Authorization:`Bearer ${token()}`}}, seccion.prioridad);
        data = resultado.data;
        if (!resultado.response.ok || !data?.ok) throw new Error(data?.error || 'No se pudo obtener la información.');
      }
      if (signal.aborted || guard.isLeaving()) return;
      seccion.render?.(data, filtros);
      if (seccion.vacia?.(data)) mostrarEstadoSeccion(seccion, 'vacia', 'Sin datos para el período.');
      else mostrarEstadoSeccion(seccion, 'lista');
    } catch (error) {
      if (!signal.aborted && !guard.isLeaving()) mostrarEstadoSeccion(seccion, 'error', error.message || 'Falló la consulta.');
    } finally {
      if (seccion.controller === controller && !guard.isLeaving()) actualizarProgreso();
    }
  }

  function cerrarDetalleCotizacion() {
    cotizacionActiva = null;
    const modal = document.getElementById('modalCotizacionDashboard');
    modal?.classList.remove('is-open');
    modal?.setAttribute('aria-hidden', 'true');
  }

  function invalidarDetalles(cambios) {
    if (cambios.has('cartera')) {
      carteraDetalle?.controller.abort();
      carteraDetalle = null;
    }
    if (cambios.has('guias')) {
      guard.cancelarRutas([API+'/guias-despacho/detalle/']);
      guiasDespachoDetalleCache.clear();
      cerrarDetalleGuia();
    }
    if (cambios.has('ventas')) {
      guard.cancelarRutas(['/api/ventas/detalle/']);
      cerrarModal();
    }
    if (cambios.has('cotizaciones')) {
      cotizacionesDetalle?.controller.abort();
      cotizacionesDetalle = null;
      cerrarDetalleCotizacion();
      for (const id of ['tbodyCotizacionesPreviewMonth', 'tbodyCotizacionesPreviewTotal']) {
        document.getElementById(id)?.replaceChildren();
      }
    }
    if (cambios.has('concurso')) {
      guard.cancelarRutas([API+'/concurso-detalle', API+'/concurso-ranking']);
      window.ConcursoDetalleModal?.close();
      document.getElementById('concursoRankingDialog')?.close();
    }
  }

  function actualizarDashboard({forzar = false, reintento, ingreso = false} = {}) {
    if (guard.isLeaving()) return;
    if (!ingreso) ocultarCargaInicial();
    const muestras = getParams(true);
    const cambioDisponibilidadCotizaciones = actualizarPeriodoCotizaciones(muestras);
    const soloMuestras = muestras.anio === 2025;
    if (!soloMuestras) ultimoPeriodoVentas = muestras;
    const ventas = getParams();
    const aviso = document.getElementById('periodoSoloMuestras');
    if (aviso) {
      aviso.hidden = !soloMuestras;
      if (soloMuestras) aviso.textContent = `Muestras usa ${etiquetaPeriodo(muestras)}. Los demás indicadores mensuales de Ventas conservan ${etiquetaPeriodo(ventas)}. Evolución y Cotizaciones indican su propio período.`;
    }
    const hoy = new Intl.DateTimeFormat('sv-SE', {timeZone:'America/Santiago',year:'numeric',month:'2-digit',day:'2-digit'}).format(new Date());
    const contexto = {ventas, muestras, cartera:getCarteraParams(), hoy};
    const cambioSesion = sesionActual !== token();
    sesionActual = token();
    const cambios = [];
    guard.actualizarCola(() => {
      for (const seccion of secciones) {
        const filtros = seccion.filtros(contexto);
        const clave = JSON.stringify(filtros);
        seccion.indicarPeriodo = soloMuestras;
        seccion.periodo = seccion.id === 'cotizaciones' && !cotizacionesMesDisponible ? 'Histórico acumulado'
          : filtros.desde ? `${periodoCotizaciones} hasta ${filtros.hasta.split('-').reverse().join('-')} · histórico acumulado disponible`
          : filtros.mes ? etiquetaPeriodo(filtros) : `Año ${filtros.anio}`;
        if (!forzar && !cambioSesion && reintento !== seccion.id && seccion.clave === clave) {
          mostrarEstadoSeccion(seccion, seccion.fase, seccion.mensaje);
          continue;
        }
        seccion.clave = clave;
        seccion.controller?.abort();
        cambios.push({seccion, filtros});
      }
      const cambiosPorSeccion = new Set(cambios.map(({seccion})=>seccion.id));
      invalidarDetalles(cambiosPorSeccion);
      if (cambioDisponibilidadCotizaciones && !cambiosPorSeccion.has('cotizaciones')
          && document.querySelector('[data-cot-body="month"]:not([hidden])')) {
        void cargarVistaCotizaciones('month');
      }
      for (const {seccion, filtros} of cambios) {
        if (seccion.aplica && !seccion.aplica(filtros)) {
          seccion.controller = null;
          const card = document.getElementById('kpiConcursoCard');
          if (card) card.hidden = true;
          mostrarEstadoSeccion(seccion, 'omitida');
        } else {
          seccion.controller = new AbortController();
          mostrarEstadoSeccion(seccion, 'cargando');
          void cargarSeccion(seccion, filtros, seccion.controller);
        }
      }
      const seccionesPendientes = secciones.filter(seccion=>seccion.fase==='cargando');
      if (cambios.length && seccionesPendientes.length) {
        loteActual = {secciones:seccionesPendientes, inicial:!loteActual};
        actualizarProgreso();
      }
    });
  }

  // ── Init ──────────────────────────────────────────────────────────────────────────────────
  async function init() {
    guard.configurarDashboard(CONCURRENCIA_DASHBOARD, ESPERA_SOLICITUD_MS, mostrarSalidaDashboard);
    mostrarCargaInicial();
    const limiteSesion = setTimeout(ocultarCargaInicial, ESPERA_SOLICITUD_MS);
    const usuario = await verificarSesion();
    clearTimeout(limiteSesion);
    if (!usuario) return ocultarCargaInicial();
    cargarSidebar(usuario);
    initSelectores();
    initCarteraCards();
    initConcursoCard();
    ensureCotizacionesSection();
    ensureGuiasSection();
    setCotizacionesPreview('month', false);
    registrarSecciones();

    ['filtroMes', 'filtroAnio'].forEach(id => {
      const el = document.getElementById(id);
      if (el && !el.dataset.boundDashboard) {
        el.addEventListener('change', () => actualizarDashboard());
        el.dataset.boundDashboard = '1';
      }
    });

    const bVentas = document.getElementById('busquedaVentas');
    if (bVentas) bVentas.addEventListener('input', aplicarFiltrosVentasMes);

    const selVend = document.getElementById('filtroVendedorVentas');
    if (selVend) selVend.addEventListener('change', e => {
      filtroVendedorActivo = e.target.value;
      aplicarFiltrosVentasMes();
    });

    document.querySelectorAll('.tipo-toggle').forEach(btn => {
      btn.addEventListener('click', () => {
        const tipo = btn.dataset.tipo;
        if (tiposActivos.has(tipo)) {
          if (tiposActivos.size > 1) { tiposActivos.delete(tipo); btn.classList.remove('tipo-toggle--activo'); }
        } else {
          tiposActivos.add(tipo); btn.classList.add('tipo-toggle--activo');
        }
        aplicarFiltrosVentasMes();
      });
    });

    const modalCerrar = document.getElementById('modalCerrar');
    if (modalCerrar) modalCerrar.addEventListener('click', cerrarModal);
    const modalOverlay = document.getElementById('modalOverlay');
    if (modalOverlay) modalOverlay.addEventListener('click', e => { if (e.target===e.currentTarget) cerrarModal(); });
    document.addEventListener('keydown', e => { if (e.key==='Escape') cerrarModal(); });
    document.getElementById('modalCotizacionDashboard')?.addEventListener('click', event => {
      if (event.target instanceof HTMLElement && event.target.dataset.close === 'true') {
        const modal = document.getElementById('modalCotizacionDashboard');
        if (modal) {
          modal.classList.remove('is-open');
          modal.setAttribute('aria-hidden', 'true');
        }
      }
    });
    document.getElementById('modalGuiaDespachoDashboard')?.addEventListener('click', event => {
      if (event.target instanceof HTMLElement && event.target.dataset.guiaClose === 'true') {
        cerrarDetalleGuia();
      }
    });
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape') {
        const modal = document.getElementById('modalCotizacionDashboard');
        if (modal) {
          modal.classList.remove('is-open');
          modal.setAttribute('aria-hidden', 'true');
        }
        cerrarDetalleGuia();
      }
    });
    const btnAct = document.getElementById('btnActualizar');
    if (btnAct) btnAct.addEventListener('click', () => actualizarDashboard({forzar:true}));

    actualizarDashboard({ingreso:true});
    window.GICOTEXLecturas?.primerDespacho();
  }

  if (document.readyState==='loading') document.addEventListener('DOMContentLoaded', init);
  else init();

})();
