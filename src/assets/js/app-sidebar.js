'use strict';

/**
 * app-sidebar.js
 * Sidebar central basado en catálogo completo de menús activos.
 * Presenta el catálogo con los accesos efectivos de la sesión.
 */
(function () {
  if (window.__APP_SIDEBAR_LOADED__) return;
  window.__APP_SIDEBAR_LOADED__ = true;
  let resolveSidebarReady;
  let menuRenderizado = '';
  window.appSidebarReady = new Promise(resolve => { resolveSidebarReady = resolve; });
  const FEATURE_FLAGS = {
    alertas: true,
    mensajeria: false,
  };

  const SIDEBAR_COLLAPSED_KEY = 'texproSidebarCollapsed';

  const NO_ACCESS_URL = '/src/modulo/varios/sin-acceso/index.html';
  const VENTAS_DASHBOARD_URL = '/src/modulo/ventas/dashboard/index.html';
  const VENTAS_SOLICITUDES_CP_URL = '/src/modulo/ventas/clientes-prospectos/index.html';
  const GERENCIA_VENDOR_SALES_URL = '/src/modulo/gerencia/comercial/ventas-vendedor/index.html';
  const GERENCIA_SAMPLE_CONTROL_URL = '/src/modulo/gerencia/comercial/control-muestras/index.html';
  const FACTURACION_SAMPLE_CONTROL = 'facturacion_control_muestras';
  const AEROSOLES_SAMPLE_CONTROL = 'aerosoles_control_muestras';
  const SAMPLE_CONTROL_ALIASES = new Set([FACTURACION_SAMPLE_CONTROL, AEROSOLES_SAMPLE_CONTROL]);
  const FACTURACION_URL_LEGADA = '/src/modulo/facturacion/facturacion/index.html';
  const GERENCIA_SALES_CONTEST_URL = '/src/modulo/gerencia/comercial/concurso-ventas/2026/index.html';
  const GERENCIA_SALES_CONTEST_LEGACY_URL = '/src/modulo/gerencia/comercial/concurso-ventas/index.html';
  const ADMIN_SALES_CONTEST_URL = '/src/modulo/admin/concurso-ventas/2026/index.html';
  const ADMIN_SALES_CONTEST_LEGACY_URL = '/src/modulo/admin/promedios-concurso/index.html';
  const EXTRA_ITEMS = [];

  const ICON_SVGS = {
    dashboard: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <rect x="3" y="4" width="7" height="7" rx="1.6"></rect>
        <rect x="14" y="4" width="7" height="4" rx="1.6"></rect>
        <rect x="14" y="10" width="7" height="10" rx="1.6"></rect>
        <rect x="3" y="13" width="7" height="7" rx="1.6"></rect>
      </svg>`,
    monitor: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <rect x="3" y="5" width="18" height="12" rx="2"></rect>
        <path d="M8 21h8"></path>
        <path d="M12 17v4"></path>
      </svg>`,
    clipboard: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <rect x="5" y="4" width="14" height="16" rx="2"></rect>
        <path d="M9 4.5h6"></path>
        <path d="M9 11l2.2 2.2L16 8.4"></path>
      </svg>`,
    wallet: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path d="M4 7.5A2.5 2.5 0 0 1 6.5 5H19a1 1 0 0 1 1 1v3"></path>
        <rect x="3" y="8" width="18" height="11" rx="2"></rect>
        <path d="M16 13h3"></path>
      </svg>`,
    receipt: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path d="M6 3h12v18l-3-1.6-3 1.6-3-1.6L6 21V3Z"></path>
        <path d="M9 8h6"></path>
        <path d="M9 12h6"></path>
        <path d="M9 16h3"></path>
      </svg>`,
    users: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path d="M16 21v-2a4 4 0 0 0-4-4H7a4 4 0 0 0-4 4v2"></path>
        <circle cx="9.5" cy="7" r="4"></circle>
        <path d="M22 21v-2a4 4 0 0 0-3-3.87"></path>
        <path d="M16 3.13a4 4 0 0 1 0 7.75"></path>
      </svg>`,
    cart: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path d="M4 5h2l2.2 10.2a2 2 0 0 0 2 1.6h6.9a2 2 0 0 0 1.9-1.4L21 8H7"></path>
        <circle cx="10" cy="20" r="1.5"></circle>
        <circle cx="18" cy="20" r="1.5"></circle>
      </svg>`,
    chart: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path d="M4 19h16"></path>
        <path d="M7 16V9"></path>
        <path d="M12 16V5"></path>
        <path d="M17 16v-4"></path>
        <path d="M6 12l4-4 4 3 4-5"></path>
      </svg>`,
    flask: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path d="M9 3h6"></path>
        <path d="M10 3v6l-5 8.5A2.3 2.3 0 0 0 7 21h10a2.3 2.3 0 0 0 2-3.5L14 9V3"></path>
        <path d="M8 15h8"></path>
        <path d="M10 18h4"></path>
      </svg>`,
    trophy: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path d="M8 4h8v4a4 4 0 0 1-8 0V4Z"></path>
        <path d="M8 6H5a2 2 0 0 0 2 4h1"></path>
        <path d="M16 6h3a2 2 0 0 1-2 4h-1"></path>
        <path d="M12 12v4"></path>
        <path d="M9 20h6"></path>
        <path d="M10 16h4l1 4H9l1-4Z"></path>
      </svg>`,
    tools: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path d="M14.7 3.5a4.5 4.5 0 0 0-4.2 6L4 16l-1 4 4-1 6.5-6.5a4.5 4.5 0 0 0 6-4.2l-2.7 1-2.1-2.1 1-2.7z"></path>
        <path d="M16.8 13.2 20.5 17"></path>
      </svg>`,
    boxes: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path d="M3 7.5 12 3l9 4.5-9 4.5-9-4.5Z"></path>
        <path d="M3 7.5V17l9 4.5 9-4.5V7.5"></path>
        <path d="M12 12v9"></path>
      </svg>`,
    headset: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path d="M4 13a8 8 0 0 1 16 0"></path>
        <rect x="3" y="13" width="4" height="6" rx="1.2"></rect>
        <rect x="17" y="13" width="4" height="6" rx="1.2"></rect>
        <path d="M7 17v2.5A2.5 2.5 0 0 0 9.5 22h2.5"></path>
      </svg>`,
    handshake: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <path d="M7 11l3-3a2.5 2.5 0 0 1 3.5 0l.5.5"></path>
        <path d="M13 8.5 16 6l5 5-2.5 2.5"></path>
        <path d="M3 11l5-5 3 3"></path>
        <path d="M8 15l2 2a2 2 0 0 0 2.8 0L18 12"></path>
        <path d="M6 13l2 2"></path>
      </svg>`,
    coins: `
      <svg viewBox="0 0 24 24" aria-hidden="true" focusable="false">
        <ellipse cx="12" cy="6" rx="7" ry="3"></ellipse>
        <path d="M5 6v5c0 1.7 3.1 3 7 3s7-1.3 7-3V6"></path>
        <path d="M5 11v5c0 1.7 3.1 3 7 3s7-1.3 7-3v-5"></path>
      </svg>`,
  };

  const GENERAL_ITEM = {
    id: 'extra-general',
    codigo: 'general',
    nombre: 'General',
    url: '/src/modulo/general/general/index.html',
    icono: '🏠',
    grupo: 'General',
    orden: 0,
    extra: false,
  };

  const GROUP_ICONS = {
    General: '🏠',
    Ventas: '💰',
    RRHH: 'users',
    Laboratorio: '🧪',
    'Soporte TI': 'headset',
    Gerencia: '📈',
    Cobranza: 'wallet',
    Adquisiciones: 'cart',
  };

  const GROUP_SUBMENUS = {
    Gerencia: [
      {
        id: 'comercial',
        nombre: 'Comercial',
        icono: 'chart',
        items: [
          { codigo: 'gerencia', nombre: 'Dashboard' },
          { codigo: 'gerencia_estadisticas_ventas', nombre: 'Estadísticas de Ventas' },
          { codigo: 'gerencia_ventas_vendedor', nombre: 'Ventas por Vendedor' },
          { codigo: 'gerencia_control_muestras', nombre: 'Control de Muestras' },
          { codigo: 'gerencia_concurso_ventas', nombre: '2026' },
        ],
      },
      {
        id: 'finanzas',
        nombre: 'Finanzas',
        icono: 'dashboard',
        items: [
          { codigo: 'gerencia_dashboard_finanzas', nombre: 'Dashboard' },
        ],
      },
    ],
  };

  let realtimeCargaFallida = false;
  function ensureRealtimeClientLoaded() {
    if (window.GICOTEXLecturas || document.getElementById('gicotexRealtimeClientScript')) return;
    realtimeCargaFallida = false;
    const script = document.createElement('script');
    script.id = 'gicotexRealtimeClientScript';
    script.src = '/src/assets/js/realtime-client.js?v=1.1.1';
    script.defer = true;
    document.head.appendChild(script);
  }

  function comprobarCargaRealtime(event) {
    if (event.target?.id !== 'gicotexRealtimeClientScript' || window.GICOTEXLecturas) return;
    event.target.remove();
    realtimeCargaFallida = true;
  }
  window.addEventListener('error', comprobarCargaRealtime, true);
  window.addEventListener('load', comprobarCargaRealtime, true);
  for (const evento of ['online', 'focus', 'pageshow']) {
    window.addEventListener(evento, () => {
      if (realtimeCargaFallida) ensureRealtimeClientLoaded();
    });
  }

  function normalizarTexto(valor) {
    return String(valor || '')
      .trim()
      .normalize('NFD')
      .replace(/[\u0300-\u036f]/g, '');
  }

  function escapeHtml(value) {
    return String(value ?? '')
      .replace(/&/g, '&amp;')
      .replace(/</g, '&lt;')
      .replace(/>/g, '&gt;')
      .replace(/"/g, '&quot;')
      .replace(/'/g, '&#39;');
  }

  const TEXPRO_TEXT_EMPTY_MARKERS = new Set(['-', '\u2013', '\u2014']);
  const TEXPRO_TEXT_MARKER_REGEX = /[\u00C3\u00C2\u00E2\uFFFD]/;

  function texproMojibakeScore(value) {
    const text = String(value ?? '');
    return (text.match(/[\u00C3\u00C2\u00E2]/g) || []).length + (text.includes('\uFFFD') ? 1 : 0);
  }

  function texproRecoverText(value) {
    if (value === null || value === undefined) return '';

    const text = String(value).trim();
    if (!text) return '';
    if (!TEXPRO_TEXT_MARKER_REGEX.test(text)) return text;

    let best = text;
    let bestScore = texproMojibakeScore(text);
    let current = text;

    for (let i = 0; i < 3; i += 1) {
      let next = current;

      try {
        if (typeof TextDecoder !== 'undefined') {
          const bytes = Uint8Array.from(current, ch => ch.charCodeAt(0) & 0xff);
          next = new TextDecoder('utf-8').decode(bytes);
        }
      } catch {
        next = current;
      }

      if (!next || next === current) break;

      const score = texproMojibakeScore(next);
      if (score < bestScore) {
        best = next;
        bestScore = score;
      }

      current = next;
      if (score === 0) break;
    }

    return best.trim();
  }

  function texproDisplayText(value, fallback = '') {
    const text = texproRecoverText(value);
    if (!text) return fallback;
    if (TEXPRO_TEXT_EMPTY_MARKERS.has(text)) return '-';
    return text;
  }

  function texproDisplayValue(value, fallback = '-') {
    const text = texproDisplayText(value, fallback);
    return text === '' ? fallback : text;
  }

  function normalizeTexproTextNode(node) {
    if (!node) return;

    if (node.nodeType === Node.TEXT_NODE) {
      const next = texproDisplayValue(node.nodeValue, '');
      if (next !== node.nodeValue) {
        node.nodeValue = next;
      }
      return;
    }

    if (node.nodeType !== Node.ELEMENT_NODE) {
      return;
    }

    ['title', 'placeholder', 'aria-label', 'alt'].forEach(attr => {
      if (!node.hasAttribute || !node.hasAttribute(attr)) return;
      const current = node.getAttribute(attr);
      const next = texproDisplayText(current, '');
      if (next !== current) {
        node.setAttribute(attr, next);
      }
    });

    node.childNodes.forEach(normalizeTexproTextNode);
  }

  function installTexproTextNormalizer() {
    if (window.__TEXPRO_TEXT_NORMALIZER_INSTALLED__) return;
    window.__TEXPRO_TEXT_NORMALIZER_INSTALLED__ = true;
    window.TexproText = Object.freeze({
      normalize: texproRecoverText,
      displayText: texproDisplayText,
      displayValue: texproDisplayValue,
      escapeHtml,
    });

    const run = () => {
      if (!document.body) return;
      normalizeTexproTextNode(document.body);

      const observer = new MutationObserver(mutations => {
        mutations.forEach(mutation => {
          if (mutation.type === 'characterData') {
            normalizeTexproTextNode(mutation.target);
            return;
          }

          mutation.addedNodes.forEach(normalizeTexproTextNode);
        });
      });

      observer.observe(document.body, { childList: true, subtree: true, characterData: true });
    };

    if (document.readyState === 'loading') {
      document.addEventListener('DOMContentLoaded', run, { once: true });
    } else {
      run();
    }
  }

  installTexproTextNormalizer();

  function obtenerNombreUsuario(usuario) {
    return String(
      usuario?.nombre
      || usuario?.name
      || usuario?.usuario
      || usuario?.email
      || 'Usuario'
    ).trim();
  }

  function obtenerAreaUsuario(usuario) {
    return String(
      usuario?.area
      || usuario?.perfil_nombre
      || usuario?.perfil
      || ''
    ).trim();
  }

  function obtenerInicialUsuario(usuario) {
    const fuente = obtenerNombreUsuario(usuario) || String(usuario?.email || usuario?.usuario || 'U');
    const partes = fuente.split(/\s+/).filter(Boolean);
    const inicial = partes.slice(0, 2).map(parte => parte.charAt(0).toUpperCase()).join('');
    return inicial || 'U';
  }

  function renderUsuarioSidebarConEstado(usuario, estadoFallback = 'Sin sesión activa') {
    const avatar = document.getElementById('userAvatar');
    const nombreEl = document.getElementById('userName');
    const areaEl = document.getElementById('userArea');

    const nombre = usuario ? obtenerNombreUsuario(usuario) : estadoFallback;
    const area = usuario ? obtenerAreaUsuario(usuario) : '';
    const inicial = usuario ? obtenerInicialUsuario(usuario) : '?';
    if (avatar && avatar.textContent !== inicial) avatar.textContent = inicial;
    if (nombreEl && nombreEl.textContent !== nombre) nombreEl.textContent = nombre;
    if (areaEl && areaEl.textContent !== area) areaEl.textContent = area;
  }

  function renderIconMarkup(icono, fallback = '•', className = 'nav-icon') {
    const key = normalizarTexto(icono).toLowerCase();
    const svg = ICON_SVGS[key];
    if (svg) {
      return `<span class="${className} nav-icon--svg nav-icon--${key}" aria-hidden="true">${svg}</span>`;
    }

    const text = String(icono || fallback).trim() || fallback;
    return `<span class="${className} nav-icon--text" aria-hidden="true">${escapeHtml(text)}</span>`;
  }

  function normalizarUrl(url) {
    let valor = String(url || '').trim();
    if (!valor) return '';
    if (!valor.startsWith('/')) valor = `/${valor}`;
    valor = valor.replace(/\/+$/, '');
    valor = valor.replace(/\/index\.html$/, '/index.html');
    return valor;
  }

  function rutaActual() {
    return normalizarUrl(window.location.pathname);
  }

  function normalizarMenus(menus) {
    return (menus || [])
      .map(menu => ({
        id: menu?.id ?? null,
        codigo: normalizarTexto(menu?.codigo),
        nombre: String(menu?.nombre || '').trim(),
        url: normalizarUrl(menu?.url),
        icono: String(menu?.icono || '').trim() || '•',
        grupo: (() => {
          const codigo = normalizarTexto(menu?.codigo);
          const grupo = String(menu?.grupo || 'General').trim() || 'General';
          if (codigo === 'rrhh' || codigo.startsWith('rrhh_')) return 'RRHH';
          if (codigo.startsWith('gerencia')) return 'Gerencia';
          return grupo;
        })(),
        orden: Number(menu?.orden ?? 0) || 0,
        extra: Boolean(menu?.extra),
        permisoCodigo: normalizarTexto(menu?.permisoCodigo),
      }))
      .filter(menu => menu.id !== null && menu.nombre && menu.url)
      .filter(menu => menu.codigo !== 'rrhh_reportes_compartidos')
      .filter(menu => (FEATURE_FLAGS.mensajeria ? true : menu.codigo !== 'mensajeria'))
      .filter(menu => (FEATURE_FLAGS.alertas ? true : menu.codigo !== 'alertas'));
  }

  function construirCatalogo(allMenus, esJefatura) {
    const catalogo = normalizarMenus(allMenus);
    const aliasesMuestras = catalogo.filter(menu => SAMPLE_CONTROL_ALIASES.has(menu.codigo));
    const map = new Map(catalogo.filter(menu => !SAMPLE_CONTROL_ALIASES.has(menu.codigo)).map(menu => [menu.url, menu]));

    if (esJefatura && !catalogo.some(menu => normalizarTexto(menu.grupo).toLowerCase() === 'ventas')) {
      map.set(VENTAS_DASHBOARD_URL, {
        id: 'catalogo-ventas', codigo: 'ventas_dashboard', nombre: 'Dashboard',
        url: VENTAS_DASHBOARD_URL, icono: 'chart', grupo: 'Ventas', orden: 2,
      });
    }
    if (esJefatura && !map.has(VENTAS_SOLICITUDES_CP_URL) && !catalogo.some(menu => menu.codigo === 'ventas_clientes_prospectos')) {
      map.set(VENTAS_SOLICITUDES_CP_URL, {
        id: 'catalogo-solicitudes-cp', codigo: 'ventas_clientes_prospectos', nombre: 'Solicitudes C&P',
        url: VENTAS_SOLICITUDES_CP_URL, icono: 'handshake', grupo: 'Ventas', orden: 5,
      });
    }

    if (!map.has(normalizarUrl(GENERAL_ITEM.url))) {
      map.set(normalizarUrl(GENERAL_ITEM.url), {
        ...GENERAL_ITEM,
        url: normalizarUrl(GENERAL_ITEM.url),
      });
    }

    const gerenciaBase = catalogo.find(menu => menu.codigo === 'gerencia');
    const ventasVendedorUrl = normalizarUrl(GERENCIA_VENDOR_SALES_URL);
    if (gerenciaBase && !map.has(ventasVendedorUrl)) {
      map.set(ventasVendedorUrl, {
        ...gerenciaBase,
        id: 'derived-gerencia-ventas-vendedor',
        codigo: 'gerencia_ventas_vendedor',
        permisoCodigo: 'gerencia',
        nombre: 'Ventas por Vendedor',
        url: ventasVendedorUrl,
        icono: 'chart',
        orden: 3,
        extra: false,
      });
    }

    const controlMuestrasUrl = normalizarUrl(GERENCIA_SAMPLE_CONTROL_URL);
    if (gerenciaBase && !map.has(controlMuestrasUrl)) {
      map.set(controlMuestrasUrl, {
        ...gerenciaBase,
        id: 'derived-gerencia-control-muestras',
        codigo: 'gerencia_control_muestras',
        permisoCodigo: 'gerencia',
        nombre: 'Control de Muestras',
        url: controlMuestrasUrl,
        icono: 'flask',
        orden: 4,
        extra: false,
      });
    }

    const concursoVentasUrl = normalizarUrl(GERENCIA_SALES_CONTEST_URL);
    const concursoAnterior = map.get(normalizarUrl(GERENCIA_SALES_CONTEST_LEGACY_URL));
    if (concursoAnterior) map.delete(normalizarUrl(GERENCIA_SALES_CONTEST_LEGACY_URL));
    const concursoPermiso = concursoAnterior || gerenciaBase;
    if (concursoPermiso && !map.has(concursoVentasUrl)) {
      map.set(concursoVentasUrl, {
        ...concursoPermiso,
        id: concursoAnterior?.id ?? 'derived-gerencia-concurso-ventas',
        codigo: 'gerencia_concurso_ventas',
        permisoCodigo: concursoPermiso.codigo,
        nombre: '2026',
        url: concursoVentasUrl,
        icono: 'trophy',
        orden: 5,
        extra: false,
      });
    }

    const administracionBase = catalogo.find(menu => menu.codigo === 'administracion');
    const adminConcursoUrl = normalizarUrl(ADMIN_SALES_CONTEST_URL);
    const promediosAnterior = map.get(normalizarUrl(ADMIN_SALES_CONTEST_LEGACY_URL));
    if (promediosAnterior) map.delete(normalizarUrl(ADMIN_SALES_CONTEST_LEGACY_URL));
    if (!map.has(adminConcursoUrl)) {
      const adminBase = administracionBase || {};
      map.set(adminConcursoUrl, {
        ...adminBase,
        id: 'derived-administracion-concurso-ventas',
        codigo: 'administracion_concurso_ventas',
        permisoCodigo: adminBase.codigo || 'administracion',
        nombre: '2026',
        url: adminConcursoUrl,
        icono: 'trophy',
        grupo: adminBase.grupo || 'Administración',
        orden: Number(adminBase.orden || 0) + 1,
        extra: false,
      });
    }

    EXTRA_ITEMS.forEach(item => {
      const url = normalizarUrl(item.url);
      map.set(url, {
          ...(map.get(url) || {}),
          id: item.id,
          codigo: normalizarTexto(item.codigo),
          nombre: String(item.nombre || '').trim(),
          url,
          icono: String(item.icono || '').trim() || '•',
          grupo: (() => {
            const codigo = normalizarTexto(item.codigo);
            const grupo = String(item.grupo || 'General').trim() || 'General';
            if (codigo === 'rrhh' || codigo.startsWith('rrhh_')) return 'RRHH';
            if (codigo.startsWith('gerencia')) return 'Gerencia';
            return grupo;
          })(),
          orden: Number(item.orden ?? 0) || 0,
          extra: true,
        });
    });

    return [...map.values(), ...aliasesMuestras];
  }

  function agruparMenus(menus) {
    const grupos = new Map();

    menus.forEach(menu => {
      const nombreGrupo = menu.grupo || 'General';
      if (!grupos.has(nombreGrupo)) {
        grupos.set(nombreGrupo, {
          nombre: nombreGrupo,
          icono: GROUP_ICONS[nombreGrupo] || menu.icono || '📁',
          items: [],
        });
      }

      const grupo = grupos.get(nombreGrupo);
      grupo.items.push(menu);
      if (!grupo.icono && menu.icono) grupo.icono = menu.icono;
    });

    const prioridadGrupo = nombre => nombre === 'General' ? 0 : nombre === 'Administración' ? 1 : 2;
    return Array.from(grupos.values())
      .map(grupo => ({
        ...grupo,
        items: grupo.items.sort((a, b) => (a.orden - b.orden) || a.nombre.localeCompare(b.nombre, 'es')),
      }))
      .sort((a, b) => (prioridadGrupo(a.nombre) - prioridadGrupo(b.nombre)) || a.nombre.localeCompare(b.nombre, 'es'));
  }

  function crearIndicePermisos(usuario) {
    const perfiles = Array.isArray(usuario?.perfiles) ? usuario.perfiles : [];
    const area = normalizarTexto(usuario?.area).toLowerCase().replace(/[^a-z]+/g, '_');
    const esJefatura = area === 'jefatura_comercial' || perfiles.some(perfil =>
      ['jefe_comercial','jefatura_comercial'].includes(perfil?.codigo) && (perfil.activo ?? true));
    const menusEfectivos = esJefatura
      ? [...(usuario?.menus || []), ...(usuario?.menus_directos || [])].filter(menu => Boolean(menu?.activo ?? true) && String(menu?.activo) !== '0')
      : usuario?.menus;
    const permitidos = normalizarMenus(menusEfectivos);
    const ids = new Set();
    const codigos = new Set();
    const urls = new Set();

    permitidos.forEach(menu => {
      if (menu.id !== null && menu.id !== undefined) ids.add(String(menu.id));
      if (menu.codigo) codigos.add(menu.codigo);
      if (menu.url) urls.add(menu.url);
    });

    const tieneCodigoPrincipal = (usuario?.vendedores || []).some(row =>
      String(row.cod_vendedor ?? '').trim() && String(row.tipo ?? '').trim().toUpperCase() === 'P');
    const bloquearVentas = esJefatura && (!tieneCodigoPrincipal || !permitidos.some(menu =>
      esMenuVentas(menu) && !esMenuSolicitudesCP(menu) && !esMenuDevoluciones(menu)));
    const esAdmin = Number(usuario?.is_admin) === 1;
    const esJefeComercial = perfiles.some(perfil => perfil?.codigo === 'jefe_comercial'
      && Boolean(perfil.activo ?? true) && String(perfil.activo) !== '0');
    const esAdministracion = esAdmin || perfiles.some(perfil => (
      ['administracion', 'admin'].includes(normalizarTexto(perfil?.codigo ?? perfil).toLowerCase())
    ));
    if (esAdministracion) codigos.add('cobranza_clientes_prospectos');
    if (esAdmin) {
      codigos.add('jefatura_comercial');
      codigos.add('jefatura_comercial_ventas_vendedor');
      codigos.add('jefatura_comercial_historial');
      codigos.add('gerencia_control_muestras');
    }

    const devolucionesHabilitada = usuario?.devoluciones_habilitada === true;
    return { ids, codigos, urls, esJefatura, bloquearVentas, area, devolucionesHabilitada, esAdmin, esJefeComercial,
      usuarioId: usuario?.id ?? usuario?.sub };
  }

  function esMenuVentas(menu) {
    return menu?.url?.startsWith('/src/modulo/ventas/') || normalizarTexto(menu?.grupo).toLowerCase() === 'ventas'
      || menu?.codigo?.startsWith('ventas_') || ['ventas','historial_cliente'].includes(menu?.codigo);
  }

  function esMenuSolicitudesCP(menu) {
    return ['ventas_clientes_prospectos','cobranza_clientes_prospectos'].includes(menu?.codigo)
      || /^\/src\/modulo\/(?:ventas|cobranza)\/clientes-prospectos(?:\/index\.html)?$/.test(menu?.url ?? '');
  }

  function esMenuDevoluciones(menu) {
    return menu?.codigo?.endsWith('_devoluciones')
      || /^\/src\/modulo\/[^/]+\/devoluciones(?:\/|$)/.test(menu?.url ?? '');
  }

  function tienePermiso(menu, indice) {
    if (esMenuDevoluciones(menu)) return indice.devolucionesHabilitada;
    if (menu.codigo === 'facturacion_control_guias') {
      return indice.esAdmin || indice.codigos.has(menu.codigo);
    }
    if (menu.codigo === 'jefatura_comercial_notas_venta') {
      return indice.esAdmin || (indice.esJefeComercial && indice.codigos.has(menu.codigo));
    }
    if (menu.extra) return true;
    if (indice.esJefatura && esMenuSolicitudesCP(menu)) return false;
    if (indice.bloquearVentas && esMenuVentas(menu)) return false;
    return indice.ids.has(String(menu.id))
      || (menu.codigo && indice.codigos.has(menu.codigo))
      || (menu.permisoCodigo && indice.codigos.has(menu.permisoCodigo))
      || (menu.url !== GERENCIA_SAMPLE_CONTROL_URL && indice.urls.has(menu.url));
  }

  function itemActivo(item) {
    return rutaActual() === item.url;
  }

  function menuPorRuta(catalogo, pathname) {
    const path = normalizarUrl(pathname);
    return catalogo.find(menu => menu.url === path) || null;
  }

  function urlSinAcceso(menu, fromUrl) {
    const params = new URLSearchParams({
      modulo: menu?.nombre || 'Módulo restringido',
      from: normalizarUrl(fromUrl || rutaActual()),
    });
    return `${NO_ACCESS_URL}?${params.toString()}`;
  }

  function extraerUsuario(data) {
    const user = data?.user || data?.usuario || data || null;
    if (!user) return null;
    return {
      ...user,
      menus: Array.isArray(user.menus) ? user.menus : [],
    };
  }

  function usuarioTieneAccesoMenu(usuario, codigo) {
    const objetivo = normalizarTexto(codigo);
    if (!objetivo) return false;
    return (Array.isArray(usuario?.menus) ? usuario.menus : []).some(menu => normalizarTexto(menu?.codigo) === objetivo);
  }

  function obtenerTokenSesion() {
    return localStorage.getItem('token') || '';
  }

  function extraerCatalogo(data) {
    return data?.allMenus
      || data?.menusDisponibles
      || data?.user?.allMenus
      || data?.user?.menusDisponibles
      || [];
  }

  function cerrarSesion() {
    if (window.TexproSession) { window.TexproSession.logout('closed'); return; }
    try {
      localStorage.removeItem('token');
      localStorage.removeItem('user');
      localStorage.removeItem('usuario');
      sessionStorage.removeItem('texpro_user');
    } catch (err) {
      console.warn('[app-sidebar] No se pudo limpiar la sesion:', err.message);
    }

    window.location.href = '/src/modulo/varios/login/index.html';
  }

  function validarAccesoPaginaActual(catalogo, usuario, indicePermisos) {
    const actual = rutaActual();
    if (!actual || actual === NO_ACCESS_URL) return;
    if (actual === FACTURACION_URL_LEGADA && !indicePermisos.urls.has(actual)) {
      window.location.href = urlSinAcceso({nombre:'Facturación'}, actual);
      return;
    }

    const menuActual = (actual === GERENCIA_SAMPLE_CONTROL_URL
      ? catalogo.find(menu => menu.url === actual && tienePermiso(menu, indicePermisos))
      : null) || menuPorRuta(catalogo, actual);
    if (indicePermisos.esJefatura && (esMenuSolicitudesCP(menuActual) || esMenuSolicitudesCP({url:actual}))) {
      window.location.href = urlSinAcceso(menuActual || {nombre:'Solicitudes C&P'}, actual);
      return;
    }
    if (esMenuDevoluciones(menuActual) || esMenuDevoluciones({url: actual})) {
      if (!indicePermisos.devolucionesHabilitada) {
        window.location.href = urlSinAcceso(menuActual || {nombre:'Devoluciones'}, actual);
      }
      return;
    }
    if (indicePermisos.bloquearVentas && (actual.startsWith('/src/modulo/ventas/') || esMenuVentas(menuActual))) {
      window.location.href = urlSinAcceso(menuActual || {nombre:'Ventas'}, actual);
      return;
    }
    if (!menuActual) return;

    if (menuActual.extra) return;

    if (!tienePermiso(menuActual, indicePermisos)) {
      window.location.href = urlSinAcceso(menuActual, actual);
    }
  }

  function inyectarEstilos() {
    if (document.getElementById('appSidebarStyles')) return;
    const style = document.createElement('style');
    style.id = 'appSidebarStyles';
    style.textContent = `
      .sidebar {
        position: fixed !important;
        inset: 0 auto 0 0 !important;
        width: var(--sidebar-width, 240px) !important;
        height: 100vh !important;
        background: linear-gradient(180deg, var(--color-corporate-gray, #3A3A3A) 0%, var(--color-black, #1A1A1A) 100%) !important;
        color: var(--color-white, #fff) !important;
        display: flex !important;
        flex-direction: column !important;
        z-index: var(--z-sticky, 200) !important;
        overflow: hidden !important;
        box-shadow: var(--shadow-lg, 0 8px 24px rgba(0, 0, 0, 0.16)) !important;
        transition: width var(--transition-normal, 250ms ease), transform var(--transition-normal, 250ms ease) !important;
      }
      .sidebar--collapsed {
        width: 68px !important;
      }
      .sidebar[hidden] { display: none !important; }
      .sidebar:has(> #sidebarNav[aria-busy="true"]),
      body:has(#sidebarNav[aria-busy="true"]) .main-wrapper {
        transition: none !important;
      }
      .main-wrapper {
        margin-left: var(--sidebar-width, 240px) !important;
        transition: margin-left var(--transition-normal, 250ms ease) !important;
      }
      .main-wrapper--expanded {
        margin-left: 68px !important;
      }
      .sidebar--collapsed ~ .main-wrapper,
      .sidebar--collapsed + .main-wrapper {
        margin-left: 68px !important;
      }
      .sidebar-header {
        display: flex !important;
        align-items: center !important;
        gap: 8px !important;
        padding: 18px 10px 14px !important;
        border-bottom: 1px solid rgba(255, 255, 255, .08) !important;
        flex-shrink: 0 !important;
        position: relative !important;
      }
      .sidebar-logo {
        width: 34px !important;
        height: 34px !important;
        border-radius: 8px !important;
        object-fit: contain !important;
        flex-shrink: 0 !important;
      }
      .sidebar-brand {
        font-family: var(--font-primary, 'Montserrat', sans-serif) !important;
        font-weight: 700 !important;
        font-size: .98rem !important;
        color: var(--color-white, #fff) !important;
        letter-spacing: .08em !important;
      }
      .sidebar-toggle {
        margin-left: auto !important;
        width: 34px !important;
        height: 34px !important;
        display: grid !important;
        place-items: center !important;
        border: 1px solid rgba(255, 255, 255, .18) !important;
        border-radius: 9999px !important;
        background: linear-gradient(180deg, rgba(255, 255, 255, .16), rgba(255, 255, 255, .08)) !important;
        color: rgba(255, 255, 255, .96) !important;
        cursor: pointer !important;
        padding: 0 !important;
        box-shadow: 0 10px 18px rgba(0, 0, 0, .18) !important;
        transition: background var(--transition-fast, 150ms ease), color var(--transition-fast, 150ms ease), transform var(--transition-fast, 150ms ease) !important;
      }
      .sidebar-toggle:hover {
        background: rgba(0, 226, 167, .20) !important;
        color: #fff !important;
        transform: translateY(-1px) !important;
      }
      .sidebar-toggle:focus-visible {
        outline: 2px solid rgba(0, 226, 167, .85) !important;
        outline-offset: 2px !important;
      }
      .sidebar-nav {
        flex: 1 !important;
        min-height: 0 !important;
        overflow-y: auto !important;
        overflow-x: hidden !important;
        padding: 10px 6px !important;
        display: flex !important;
        flex-direction: column !important;
        gap: 2px !important;
      }
      .nav-section-title {
        display: block !important;
        font-family: var(--font-primary, 'Montserrat', sans-serif) !important;
        font-size: 10px !important;
        font-weight: 700 !important;
        letter-spacing: .1em !important;
        text-transform: uppercase !important;
        color: rgba(255, 255, 255, .35) !important;
        padding: 8px 8px 4px !important;
      }
      .nav-item,
      .nav-module-btn,
      .sidebar-nav a {
        display: flex !important;
        align-items: center !important;
        gap: 10px !important;
        min-height: 40px !important;
        padding: 9px 10px !important;
        border-radius: 8px !important;
        background: transparent !important;
        color: rgba(255, 255, 255, .78) !important;
        text-decoration: none !important;
        font-family: var(--font-secondary, 'Open Sans', sans-serif) !important;
        font-size: .86rem !important;
        font-weight: 600 !important;
        line-height: 1.2 !important;
        transition: background var(--transition-fast, 150ms ease), color var(--transition-fast, 150ms ease), transform var(--transition-fast, 150ms ease) !important;
      }
      .nav-item:hover,
      .nav-module-btn:hover,
      .sidebar-nav a:hover {
        background: rgba(255, 255, 255, .07) !important;
        color: #fff !important;
      }
      .nav-item.active,
      .nav-module-btn.is-open,
      .sidebar-nav a.active {
        background: rgba(0, 226, 167, .18) !important;
        color: #071d1a !important;
        font-weight: 700 !important;
      }
      .nav-module-btn.is-open .nav-module-chevron {
        transform: rotate(90deg) !important;
      }
      .nav-module-btn.is-open .nav-icon {
        color: #fff !important;
      }
      .nav-module {
        display: flex !important;
        flex-direction: column !important;
        gap: 2px !important;
        --module-accent: #00e2a7;
        --module-accent-2: #38bdf8;
        --module-glow: rgba(0, 226, 167, .26);
        --module-surface: rgba(0, 226, 167, .10);
      }
      .nav-module--general { --module-accent: #f97316; --module-accent-2: #22c55e; --module-glow: rgba(249, 115, 22, .28); --module-surface: rgba(249, 115, 22, .12); }
      .nav-module--ventas { --module-accent: #00e2a7; --module-accent-2: #22d3ee; --module-glow: rgba(0, 226, 167, .30); --module-surface: rgba(0, 226, 167, .12); }
      .nav-module--administracion { --module-accent: #a78bfa; --module-accent-2: #64748b; --module-glow: rgba(167, 139, 250, .28); --module-surface: rgba(167, 139, 250, .12); }
      .nav-module--bodega { --module-accent: #c084fc; --module-accent-2: #f472b6; --module-glow: rgba(192, 132, 252, .28); --module-surface: rgba(192, 132, 252, .12); }
      .nav-module--contabilidad { --module-accent: #fbbf24; --module-accent-2: #fef3c7; --module-glow: rgba(251, 191, 36, .26); --module-surface: rgba(251, 191, 36, .12); }
      .nav-module--cobranza { --module-accent: #38bdf8; --module-accent-2: #60a5fa; --module-glow: rgba(56, 189, 248, .30); --module-surface: rgba(56, 189, 248, .12); }
      .nav-module--adquisiciones { --module-accent: #34d399; --module-accent-2: #a7f3d0; --module-glow: rgba(52, 211, 153, .28); --module-surface: rgba(52, 211, 153, .12); }
      .nav-module--rrhh { --module-accent: #a78bfa; --module-accent-2: #f0abfc; --module-glow: rgba(167, 139, 250, .28); --module-surface: rgba(167, 139, 250, .12); }
      .nav-module--gerencia { --module-accent: #60a5fa; --module-accent-2: #00e2a7; --module-glow: rgba(96, 165, 250, .28); --module-surface: rgba(96, 165, 250, .12); }
      .nav-module--laboratorio { --module-accent: #2dd4bf; --module-accent-2: #67e8f9; --module-glow: rgba(45, 212, 191, .28); --module-surface: rgba(45, 212, 191, .12); }
      .nav-module--produccion { --module-accent: #94a3b8; --module-accent-2: #22d3ee; --module-glow: rgba(148, 163, 184, .24); --module-surface: rgba(148, 163, 184, .12); }
      .nav-module--facturacion { --module-accent: #fb923c; --module-accent-2: #fde68a; --module-glow: rgba(251, 146, 60, .26); --module-surface: rgba(251, 146, 60, .12); }
      .nav-module--soporte-ti { --module-accent: #38bdf8; --module-accent-2: #818cf8; --module-glow: rgba(56, 189, 248, .28); --module-surface: rgba(56, 189, 248, .12); }
      .nav-module--servicio-tecnico { --module-accent: #22d3ee; --module-accent-2: #eab308; --module-glow: rgba(34, 211, 238, .26); --module-surface: rgba(34, 211, 238, .12); }
      }
      .nav-module-icon {
        width: 20px !important;
        min-width: 20px !important;
        height: 20px !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        color: var(--module-accent) !important;
        border-radius: 8px !important;
        background: linear-gradient(135deg, var(--module-surface), rgba(255, 255, 255, .035)) !important;
        box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .08), 0 0 12px var(--module-glow) !important;
        flex: 0 0 20px !important;
        transition: color .18s ease, background .18s ease, box-shadow .18s ease, transform .18s ease !important;
      }
      .nav-module-icon svg {
        width: 20px !important;
        height: 20px !important;
        display: block !important;
        fill: none !important;
        stroke: currentColor !important;
        stroke-width: 2 !important;
        stroke-linecap: round !important;
        stroke-linejoin: round !important;
      }
      .nav-module-btn.is-open .nav-module-icon {
        color: #fff !important;
        background: linear-gradient(135deg, var(--module-accent), var(--module-accent-2)) !important;
        box-shadow: 0 0 18px var(--module-glow), inset 0 0 0 1px rgba(255, 255, 255, .18) !important;
      }
      .nav-module-btn:hover .nav-module-icon {
        color: #fff !important;
        background: linear-gradient(135deg, var(--module-accent), var(--module-accent-2)) !important;
        box-shadow: 0 0 18px var(--module-glow), inset 0 0 0 1px rgba(255, 255, 255, .18) !important;
        transform: translateY(-1px) scale(1.04) !important;
      }
      .nav-icon {
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        width: 20px !important;
        height: 20px !important;
        color: currentColor !important;
        flex: 0 0 20px !important;
      }
      .nav-icon svg {
        width: 20px !important;
        height: 20px !important;
        display: block !important;
        fill: none !important;
        stroke: currentColor !important;
        stroke-width: 2 !important;
        stroke-linecap: round !important;
        stroke-linejoin: round !important;
      }
      .nav-module-label {
        flex: 1 !important;
        min-width: 0 !important;
        white-space: normal !important;
        overflow-wrap: anywhere !important;
      }
      .nav-module-lock {
        font-size: .75rem !important;
        opacity: .72 !important;
      }
      .nav-module-chevron {
        font-size: .72rem !important;
        opacity: .7 !important;
        transition: transform .16s !important;
      }
      .nav-subitems {
        display: none !important;
        flex-direction: column !important;
        gap: 2px !important;
        margin: 2px 0 6px 26px !important;
      }
      .nav-module.is-open .nav-subitems {
        display: flex !important;
      }
      .nav-subitem {
        display: flex !important;
        align-items: center !important;
        gap: 8px !important;
        min-height: 32px !important;
        padding: 7px 9px !important;
        border-radius: 7px !important;
        text-decoration: none !important;
        color: rgba(255, 255, 255, .68) !important;
        font-size: .8rem !important;
        font-weight: 500 !important;
      }
      .nav-subitem:hover {
        background: rgba(255, 255, 255, .07) !important;
        color: #fff !important;
      }
      .nav-subitem.active {
        background: var(--color-primary, #00E2A7) !important;
        color: #06211d !important;
        font-weight: 700 !important;
      }
      .nav-subitem.is-locked {
        color: rgba(255, 255, 255, .42) !important;
      }
      .nav-subitem.is-locked:hover {
        color: rgba(255, 255, 255, .72) !important;
      }
      .nav-subitem .nav-label {
        flex: 1 !important;
      }
      .nav-subitem .nav-label,
      .nav-subgroup-link .nav-label {
        min-width: 0 !important;
        white-space: normal !important;
        overflow-wrap: anywhere !important;
      }
      .nav-item-icon {
        --submenu-accent: rgba(255, 255, 255, .70);
        --submenu-accent-2: rgba(255, 255, 255, .92);
        --submenu-surface: rgba(255, 255, 255, .055);
        --submenu-glow: rgba(255, 255, 255, .10);
      }
      .nav-item-icon.nav-icon--dashboard { --submenu-accent: #38bdf8; --submenu-accent-2: #93c5fd; --submenu-surface: rgba(56, 189, 248, .12); --submenu-glow: rgba(56, 189, 248, .18); }
      .nav-item-icon.nav-icon--chart { --submenu-accent: #a78bfa; --submenu-accent-2: #c4b5fd; --submenu-surface: rgba(167, 139, 250, .12); --submenu-glow: rgba(167, 139, 250, .18); }
      .nav-item-icon.nav-icon--flask { --submenu-accent: #34d399; --submenu-accent-2: #a7f3d0; --submenu-surface: rgba(52, 211, 153, .12); --submenu-glow: rgba(52, 211, 153, .18); }
      .nav-item-icon.nav-icon--trophy { --submenu-accent: #fbbf24; --submenu-accent-2: #fde68a; --submenu-surface: rgba(251, 191, 36, .12); --submenu-glow: rgba(251, 191, 36, .18); }
      .nav-item-icon.nav-icon--clipboard { --submenu-accent: #fb923c; --submenu-accent-2: #fed7aa; --submenu-surface: rgba(251, 146, 60, .12); --submenu-glow: rgba(251, 146, 60, .16); }
      .nav-item-icon.nav-icon--wallet { --submenu-accent: #38bdf8; --submenu-accent-2: #bae6fd; --submenu-surface: rgba(56, 189, 248, .12); --submenu-glow: rgba(56, 189, 248, .17); }
      .nav-item-icon.nav-icon--receipt { --submenu-accent: #f97316; --submenu-accent-2: #fdba74; --submenu-surface: rgba(249, 115, 22, .12); --submenu-glow: rgba(249, 115, 22, .16); }
      .nav-item-icon.nav-icon--users { --submenu-accent: #a78bfa; --submenu-accent-2: #ddd6fe; --submenu-surface: rgba(167, 139, 250, .12); --submenu-glow: rgba(167, 139, 250, .17); }
      .nav-item-icon.nav-icon--cart { --submenu-accent: #34d399; --submenu-accent-2: #a7f3d0; --submenu-surface: rgba(52, 211, 153, .12); --submenu-glow: rgba(52, 211, 153, .17); }
      .nav-item-icon.nav-icon--handshake { --submenu-accent: #2dd4bf; --submenu-accent-2: #99f6e4; --submenu-surface: rgba(45, 212, 191, .12); --submenu-glow: rgba(45, 212, 191, .17); }
      .nav-item-icon.nav-icon--coins { --submenu-accent: #fbbf24; --submenu-accent-2: #fde68a; --submenu-surface: rgba(251, 191, 36, .12); --submenu-glow: rgba(251, 191, 36, .18); }
      .nav-item-icon.nav-icon--monitor { --submenu-accent: #60a5fa; --submenu-accent-2: #bfdbfe; --submenu-surface: rgba(96, 165, 250, .12); --submenu-glow: rgba(96, 165, 250, .17); }
      .nav-item-icon.nav-icon--tools { --submenu-accent: #94a3b8; --submenu-accent-2: #cbd5e1; --submenu-surface: rgba(148, 163, 184, .12); --submenu-glow: rgba(148, 163, 184, .14); }
      .nav-item-icon.nav-icon--boxes { --submenu-accent: #2dd4bf; --submenu-accent-2: #99f6e4; --submenu-surface: rgba(45, 212, 191, .12); --submenu-glow: rgba(45, 212, 191, .17); }
      .nav-item-icon.nav-icon--headset { --submenu-accent: #c084fc; --submenu-accent-2: #e9d5ff; --submenu-surface: rgba(192, 132, 252, .12); --submenu-glow: rgba(192, 132, 252, .17); }
      .nav-subitem .nav-item-icon,
      .nav-subgroup-link .nav-item-icon {
        width: 22px !important;
        min-width: 22px !important;
        height: 22px !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        color: var(--submenu-accent) !important;
        border-radius: 7px !important;
        background: linear-gradient(135deg, var(--submenu-surface), rgba(255, 255, 255, .025)) !important;
        box-shadow: inset 0 0 0 1px rgba(255, 255, 255, .055), 0 0 8px var(--submenu-glow) !important;
        flex: 0 0 22px !important;
        transition: background-color .15s ease, color .15s ease, transform .15s ease, box-shadow .15s ease !important;
      }
      .nav-item-icon svg {
        width: 16px !important;
        height: 16px !important;
        display: block !important;
        fill: none !important;
        stroke: currentColor !important;
        stroke-width: 2 !important;
        stroke-linecap: round !important;
        stroke-linejoin: round !important;
      }
      .nav-subitem:hover .nav-item-icon,
      .nav-subgroup-link:hover .nav-item-icon {
        color: #fff !important;
        background: linear-gradient(135deg, var(--submenu-accent), var(--submenu-accent-2)) !important;
        box-shadow: 0 0 12px var(--submenu-glow), inset 0 0 0 1px rgba(255, 255, 255, .12) !important;
        transform: translateY(-1px) scale(1.04) !important;
      }
      .nav-subitem.active .nav-item-icon,
      .nav-subgroup-link.active .nav-item-icon {
        color: #fff !important;
        background: linear-gradient(135deg, var(--submenu-accent), var(--submenu-accent-2)) !important;
        box-shadow: 0 0 14px var(--submenu-glow), inset 0 0 0 1px rgba(255, 255, 255, .16) !important;
      }
      .nav-subitem.is-locked .nav-item-icon,
      .nav-subgroup-link.is-locked .nav-item-icon {
        color: rgba(255, 255, 255, .36) !important;
        background: rgba(255, 255, 255, .035) !important;
        box-shadow: none !important;
        opacity: .72 !important;
      }
      .nav-subgroup {
        display: flex !important;
        flex-direction: column !important;
        gap: 2px !important;
      }
      .nav-subgroup-row {
        display: grid !important;
        grid-template-columns: minmax(0, 1fr) 30px !important;
        align-items: center !important;
      }
      .nav-subgroup-link {
        min-width: 0 !important;
        min-height: 34px !important;
        padding: 7px 6px 7px 9px !important;
        border-radius: 7px 0 0 7px !important;
        color: rgba(255, 255, 255, .72) !important;
        font-size: .81rem !important;
        font-weight: 700 !important;
      }
      .nav-subgroup-link.active {
        color: #fff !important;
        background: rgba(255, 255, 255, .08) !important;
      }
      .nav-subgroup-link.is-locked {
        color: rgba(255, 255, 255, .42) !important;
      }
      .nav-subgroup-parent {
        display: flex !important;
        align-items: center !important;
        width: 100% !important;
        border: 0 !important;
        background: transparent !important;
        text-align: left !important;
        cursor: pointer !important;
      }
      .nav-subgroup-parent.active {
        background: rgba(255, 255, 255, .08) !important;
      }
      .nav-subgroup-toggle {
        width: 30px !important;
        height: 34px !important;
        display: grid !important;
        place-items: center !important;
        padding: 0 !important;
        border: 0 !important;
        border-radius: 0 7px 7px 0 !important;
        background: transparent !important;
        color: rgba(255, 255, 255, .68) !important;
        cursor: pointer !important;
      }
      .nav-subgroup-toggle:hover,
      .nav-subgroup-toggle:focus-visible {
        background: rgba(255, 255, 255, .08) !important;
        color: #fff !important;
      }
      .nav-subgroup.is-open > .nav-subgroup-row > .nav-subgroup-toggle .nav-module-chevron {
        transform: rotate(90deg) !important;
      }
      .nav-subgroup-items {
        display: none !important;
        flex-direction: column !important;
        gap: 2px !important;
        margin: 0 0 4px 18px !important;
      }
      .nav-subgroup.is-open > .nav-subgroup-items {
        display: flex !important;
      }
      #sidebar .nav-module-btn { font-size: 14px !important; }
      #sidebar .nav-subitem,
      #sidebar .nav-subgroup-link { font-size: 13px !important; }
      .nav-extra-badge {
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        min-width: 18px !important;
        height: 18px !important;
        margin-left: auto !important;
        padding: 0 5px !important;
        border-radius: 999px !important;
        background: #fff !important;
        color: #0f5d52 !important;
        font-size: .68rem !important;
        font-weight: 700 !important;
        line-height: 1 !important;
      }
      .sidebar-footer {
        flex-shrink: 0 !important;
        flex-shrink: 0 !important;
        padding: 12px 8px 14px !important;
        border-top: 1px solid rgba(255, 255, 255, .08) !important;
        display: flex !important;
        flex-direction: column !important;
        gap: 8px !important;
      }
      .sidebar-user {
        display: flex !important;
        align-items: center !important;
        gap: 10px !important;
        padding: 6px 8px !important;
      }
      .user-avatar {
        width: 34px !important;
        height: 34px !important;
        border-radius: 50% !important;
        background: var(--color-primary, #00E2A7) !important;
        color: #06211d !important;
        font-weight: 700 !important;
        font-size: .85rem !important;
        display: flex !important;
        align-items: center !important;
        justify-content: center !important;
        flex-shrink: 0 !important;
      }
      .user-info {
        display: flex !important;
        flex-direction: column !important;
        min-width: 0 !important;
        gap: 1px !important;
        overflow: hidden !important;
      }
      .user-name {
        font-size: 14px !important;
        line-height: 18px !important;
        font-weight: 600 !important;
        color: #fff !important;
        white-space: normal !important;
        overflow-wrap: anywhere !important;
      }
      .user-area {
        font-size: 12px !important;
        line-height: 16px !important;
        min-height: 16px !important;
        overflow-wrap: anywhere !important;
        color: rgba(255, 255, 255, .45) !important;
      }
      .btn-logout {
        display: flex !important;
        align-items: center !important;
        gap: 8px !important;
        width: 100% !important;
        padding: 8px 10px !important;
        border: none !important;
        border-radius: 8px !important;
        background: transparent !important;
        color: rgba(255, 255, 255, .52) !important;
        font-size: .82rem !important;
        cursor: pointer !important;
        transition: background var(--transition-fast, 150ms ease), color var(--transition-fast, 150ms ease) !important;
      }
      .btn-logout:hover {
        background: rgba(220, 38, 38, .16) !important;
        color: #fff !important;
      }
      .sidebar--collapsed .sidebar-brand,
      .sidebar--collapsed .nav-label,
      .sidebar--collapsed .user-info,
      .sidebar--collapsed .btn-logout-text,
      .sidebar--collapsed .nav-section-title,
      .sidebar--collapsed .nav-module-label,
      .sidebar--collapsed .nav-module-chevron,
      .sidebar--collapsed .nav-module-lock,
      .sidebar--collapsed .nav-subitems {
        display: none !important;
      }
      .sidebar--collapsed .nav-module-btn,
      .sidebar--collapsed .nav-item,
      .sidebar--collapsed .sidebar-nav a {
        justify-content: flex-start !important;
        padding-inline: 6px !important;
        min-height: 44px !important;
      }
      .sidebar--collapsed .nav-module {
        gap: 4px !important;
      }
      .sidebar--collapsed .nav-module-btn {
        width: 100% !important;
        margin: 0 auto !important;
      }
      .sidebar--collapsed .nav-subitems {
        margin: 0 !important;
        gap: 4px !important;
        padding: 0 2px 4px !important;
      }
      .sidebar--collapsed .nav-subitem {
        width: 100% !important;
        margin: 0 auto !important;
        justify-content: flex-start !important;
        padding: 7px 6px !important;
        min-height: 36px !important;
        border-radius: 10px !important;
        display: grid !important;
        grid-template-columns: 18px minmax(0, 1fr) auto !important;
        gap: 6px !important;
        align-items: center !important;
      }
      .sidebar--collapsed .nav-subitem > span:first-child {
        width: 18px !important;
        text-align: center !important;
      }
      .sidebar--collapsed .nav-subitem .nav-label {
        max-width: 1px !important;
        opacity: 0 !important;
      }
      .sidebar--collapsed .nav-extra-badge {
        margin-left: 0 !important;
      }
      .sidebar--collapsed .nav-module-icon,
      .sidebar--collapsed .nav-icon,
      .sidebar--collapsed .nav-item > span:first-child,
      .sidebar--collapsed .sidebar-nav a > span:first-child {
        width: 28px !important;
        height: 28px !important;
        border-radius: 999px !important;
        background: rgba(255, 255, 255, .10) !important;
        display: inline-grid !important;
        place-items: center !important;
        flex: 0 0 28px !important;
      }
      .sidebar--collapsed .nav-module-btn.is-open,
      .sidebar--collapsed .nav-item.active,
      .sidebar--collapsed .sidebar-nav a.active {
        background: rgba(0, 226, 167, .18) !important;
      }
      .sidebar--collapsed .sidebar-footer {
        align-items: center !important;
      }
      .sidebar--collapsed .sidebar-header {
        padding-inline: 7px !important;
        gap: 2px !important;
        flex-direction: column !important;
      }
      .sidebar--collapsed .sidebar-logo {
        width: 30px !important;
        height: 30px !important;
      }
      .sidebar--collapsed .sidebar-user {
        justify-content: center !important;
        padding-inline: 0 !important;
      }
      .sidebar--collapsed .btn-logout {
        justify-content: center !important;
        padding-inline: 0 !important;
      }
      .nav-empty {
        display:flex;
        align-items:center;
        justify-content:center;
        padding:14px 12px;
        margin:8px 0 4px;
        border-radius:12px;
        background:rgba(255,255,255,.05);
        color:rgba(255,255,255,.68);
        font-size:.82rem;
        font-weight:600;
      }
      .nav-module { display:flex; flex-direction:column; gap:2px; --module-accent:#00e2a7; --module-accent-2:#38bdf8; --module-glow:rgba(0,226,167,.26); --module-surface:rgba(0,226,167,.10); }
      .nav-module--general { --module-accent:#f97316; --module-accent-2:#22c55e; --module-glow:rgba(249,115,22,.28); --module-surface:rgba(249,115,22,.12); }
      .nav-module--ventas { --module-accent:#00e2a7; --module-accent-2:#22d3ee; --module-glow:rgba(0,226,167,.30); --module-surface:rgba(0,226,167,.12); }
      .nav-module--administracion { --module-accent:#a78bfa; --module-accent-2:#64748b; --module-glow:rgba(167,139,250,.28); --module-surface:rgba(167,139,250,.12); }
      .nav-module--bodega { --module-accent:#c084fc; --module-accent-2:#f472b6; --module-glow:rgba(192,132,252,.28); --module-surface:rgba(192,132,252,.12); }
      .nav-module--contabilidad { --module-accent:#fbbf24; --module-accent-2:#fef3c7; --module-glow:rgba(251,191,36,.26); --module-surface:rgba(251,191,36,.12); }
      .nav-module--cobranza { --module-accent:#38bdf8; --module-accent-2:#60a5fa; --module-glow:rgba(56,189,248,.30); --module-surface:rgba(56,189,248,.12); }
      .nav-module--adquisiciones { --module-accent:#34d399; --module-accent-2:#a7f3d0; --module-glow:rgba(52,211,153,.28); --module-surface:rgba(52,211,153,.12); }
      .nav-module--rrhh { --module-accent:#a78bfa; --module-accent-2:#f0abfc; --module-glow:rgba(167,139,250,.28); --module-surface:rgba(167,139,250,.12); }
      .nav-module--gerencia { --module-accent:#60a5fa; --module-accent-2:#00e2a7; --module-glow:rgba(96,165,250,.28); --module-surface:rgba(96,165,250,.12); }
      .nav-module--laboratorio { --module-accent:#2dd4bf; --module-accent-2:#67e8f9; --module-glow:rgba(45,212,191,.28); --module-surface:rgba(45,212,191,.12); }
      .nav-module--produccion { --module-accent:#94a3b8; --module-accent-2:#22d3ee; --module-glow:rgba(148,163,184,.24); --module-surface:rgba(148,163,184,.12); }
      .nav-module--facturacion { --module-accent:#fb923c; --module-accent-2:#fde68a; --module-glow:rgba(251,146,60,.26); --module-surface:rgba(251,146,60,.12); }
      .nav-module--soporte-ti { --module-accent:#38bdf8; --module-accent-2:#818cf8; --module-glow:rgba(56,189,248,.28); --module-surface:rgba(56,189,248,.12); }
      .nav-module--servicio-tecnico { --module-accent:#22d3ee; --module-accent-2:#eab308; --module-glow:rgba(34,211,238,.26); --module-surface:rgba(34,211,238,.12); }
      .nav-module-btn {
        width:100%; display:flex; align-items:center; gap:10px;
        padding:9px 10px; border:0; border-radius:8px;
        background:transparent; color:rgba(255,255,255,.72);
        font:inherit; font-size:.85rem; font-weight:700; cursor:pointer;
        text-align:left; transition:all .15s;
      }
      .nav-module-btn:hover { background:rgba(255,255,255,.07); color:#fff; }
      .nav-module-btn.is-open { color:#fff; background:rgba(255,255,255,.08); }
      .nav-module.is-current > .nav-module-btn { box-shadow:inset 2px 0 var(--module-accent); }
      .nav-module-btn.is-open .nav-icon { color:#fff !important; }
      .nav-module-icon { width:20px; min-width:20px; height:20px; display:inline-flex; align-items:center; justify-content:center; text-align:center; font-size:1rem; color:var(--module-accent) !important; border-radius:8px; background:linear-gradient(135deg,var(--module-surface),rgba(255,255,255,.035)); box-shadow:inset 0 0 0 1px rgba(255,255,255,.08),0 0 12px var(--module-glow); transition:color .18s ease,background .18s ease,box-shadow .18s ease,transform .18s ease; }
      .nav-module-icon svg { width:20px !important; height:20px !important; display:block !important; fill:none !important; stroke:currentColor !important; stroke-width:2 !important; stroke-linecap:round !important; stroke-linejoin:round !important; }
      .nav-module-btn.is-open .nav-module-icon,
      .nav-module-btn:hover .nav-module-icon { color:#fff !important; background:linear-gradient(135deg,var(--module-accent),var(--module-accent-2)); box-shadow:0 0 18px var(--module-glow),inset 0 0 0 1px rgba(255,255,255,.18); }
      .nav-module-btn:hover .nav-module-icon { transform:translateY(-1px) scale(1.04); }
      .nav-module-lock { font-size:.75rem; opacity:.72; }
      .nav-module-chevron { font-size:.72rem; opacity:.7; transition:transform .16s; }
      .nav-module-btn.is-open .nav-module-chevron { transform:rotate(90deg); }
      .nav-subitems { display:none; flex-direction:column; gap:2px; margin:2px 0 6px 26px; }
      .nav-module.is-open .nav-subitems { display:flex; }
      .nav-subitem {
        display:flex; align-items:center; gap:8px; min-height:32px;
        padding:7px 9px; border-radius:7px; text-decoration:none !important;
        color:rgba(255,255,255,.62) !important; font-size:.8rem; font-weight:500;
      }
      .nav-subitem:hover { background:rgba(255,255,255,.07); color:#fff !important; }
      .nav-subitem.active { background:var(--color-primary,#00E2A7); color:#000 !important; font-weight:700; }
      .nav-subitem.is-locked { color:rgba(255,255,255,.42) !important; }
      .nav-subitem.is-locked:hover { color:rgba(255,255,255,.72) !important; }
      .nav-item-icon { --submenu-accent:rgba(255,255,255,.70); --submenu-accent-2:rgba(255,255,255,.92); --submenu-surface:rgba(255,255,255,.055); --submenu-glow:rgba(255,255,255,.10); }
      .nav-item-icon.nav-icon--dashboard { --submenu-accent:#38bdf8; --submenu-accent-2:#93c5fd; --submenu-surface:rgba(56,189,248,.12); --submenu-glow:rgba(56,189,248,.18); }
      .nav-item-icon.nav-icon--chart { --submenu-accent:#a78bfa; --submenu-accent-2:#c4b5fd; --submenu-surface:rgba(167,139,250,.12); --submenu-glow:rgba(167,139,250,.18); }
      .nav-item-icon.nav-icon--flask { --submenu-accent:#34d399; --submenu-accent-2:#a7f3d0; --submenu-surface:rgba(52,211,153,.12); --submenu-glow:rgba(52,211,153,.18); }
      .nav-item-icon.nav-icon--trophy { --submenu-accent:#fbbf24; --submenu-accent-2:#fde68a; --submenu-surface:rgba(251,191,36,.12); --submenu-glow:rgba(251,191,36,.18); }
      .nav-item-icon.nav-icon--clipboard { --submenu-accent:#fb923c; --submenu-accent-2:#fed7aa; --submenu-surface:rgba(251,146,60,.12); --submenu-glow:rgba(251,146,60,.16); }
      .nav-item-icon.nav-icon--wallet { --submenu-accent:#38bdf8; --submenu-accent-2:#bae6fd; --submenu-surface:rgba(56,189,248,.12); --submenu-glow:rgba(56,189,248,.17); }
      .nav-item-icon.nav-icon--receipt { --submenu-accent:#f97316; --submenu-accent-2:#fdba74; --submenu-surface:rgba(249,115,22,.12); --submenu-glow:rgba(249,115,22,.16); }
      .nav-item-icon.nav-icon--users { --submenu-accent:#a78bfa; --submenu-accent-2:#ddd6fe; --submenu-surface:rgba(167,139,250,.12); --submenu-glow:rgba(167,139,250,.17); }
      .nav-item-icon.nav-icon--cart { --submenu-accent:#34d399; --submenu-accent-2:#a7f3d0; --submenu-surface:rgba(52,211,153,.12); --submenu-glow:rgba(52,211,153,.17); }
      .nav-item-icon.nav-icon--handshake { --submenu-accent:#2dd4bf; --submenu-accent-2:#99f6e4; --submenu-surface:rgba(45,212,191,.12); --submenu-glow:rgba(45,212,191,.17); }
      .nav-item-icon.nav-icon--coins { --submenu-accent:#fbbf24; --submenu-accent-2:#fde68a; --submenu-surface:rgba(251,191,36,.12); --submenu-glow:rgba(251,191,36,.18); }
      .nav-item-icon.nav-icon--monitor { --submenu-accent:#60a5fa; --submenu-accent-2:#bfdbfe; --submenu-surface:rgba(96,165,250,.12); --submenu-glow:rgba(96,165,250,.17); }
      .nav-item-icon.nav-icon--tools { --submenu-accent:#94a3b8; --submenu-accent-2:#cbd5e1; --submenu-surface:rgba(148,163,184,.12); --submenu-glow:rgba(148,163,184,.14); }
      .nav-item-icon.nav-icon--boxes { --submenu-accent:#2dd4bf; --submenu-accent-2:#99f6e4; --submenu-surface:rgba(45,212,191,.12); --submenu-glow:rgba(45,212,191,.17); }
      .nav-item-icon.nav-icon--headset { --submenu-accent:#c084fc; --submenu-accent-2:#e9d5ff; --submenu-surface:rgba(192,132,252,.12); --submenu-glow:rgba(192,132,252,.17); }
      .nav-subitem .nav-item-icon,
      .nav-subgroup-link .nav-item-icon { width:22px !important; min-width:22px !important; height:22px !important; display:inline-flex !important; align-items:center !important; justify-content:center !important; color:var(--submenu-accent) !important; border-radius:7px !important; background:linear-gradient(135deg,var(--submenu-surface),rgba(255,255,255,.025)) !important; box-shadow:inset 0 0 0 1px rgba(255,255,255,.055),0 0 8px var(--submenu-glow) !important; flex:0 0 22px !important; transition:background-color .15s ease,color .15s ease,transform .15s ease,box-shadow .15s ease !important; }
      .nav-item-icon svg { width:16px !important; height:16px !important; display:block !important; fill:none !important; stroke:currentColor !important; stroke-width:2 !important; stroke-linecap:round !important; stroke-linejoin:round !important; }
      .nav-subitem:hover .nav-item-icon,
      .nav-subgroup-link:hover .nav-item-icon,
      .nav-subitem.active .nav-item-icon,
      .nav-subgroup-link.active .nav-item-icon { color:#fff !important; background:linear-gradient(135deg,var(--submenu-accent),var(--submenu-accent-2)) !important; box-shadow:0 0 12px var(--submenu-glow),inset 0 0 0 1px rgba(255,255,255,.14) !important; }
      .nav-subitem:hover .nav-item-icon,
      .nav-subgroup-link:hover .nav-item-icon { transform:translateY(-1px) scale(1.04) !important; }
      .nav-subitem.is-locked .nav-item-icon,
      .nav-subgroup-link.is-locked .nav-item-icon { color:rgba(255,255,255,.36) !important; background:rgba(255,255,255,.035) !important; box-shadow:none !important; opacity:.72 !important; }
      .nav-extra-badge {
        display:inline-flex; align-items:center; justify-content:center;
        min-width:18px; height:18px; margin-left:auto; padding:0 5px;
        border-radius:999px; background:#fff; color:#0f5d52;
        font-size:.68rem; font-weight:700; line-height:1;
      }
      .sidebar--collapsed .nav-module-label,
      .sidebar--collapsed .nav-module-chevron,
      .sidebar--collapsed .nav-module-lock,
      .sidebar--collapsed .nav-subitems { display:none !important; }
      .sidebar--collapsed .nav-module-btn { justify-content:center; padding-inline:6px; }
      .sidebar-drawer-overlay {
        position: fixed;
        inset: 0;
        background: rgba(15, 23, 42, .42);
        backdrop-filter: blur(4px);
        -webkit-backdrop-filter: blur(4px);
        z-index: calc(var(--z-sticky, 200) - 1);
        opacity: 0;
        pointer-events: none;
        transition: opacity var(--transition-normal, 250ms ease);
      }
      .sidebar-drawer-overlay.is-visible {
        opacity: 1;
        pointer-events: auto;
      }
      .main-wrapper > .main-header.app-global-topbar {
        position: sticky !important;
        top: 0 !important;
        z-index: 100 !important;
        min-height: 60px !important;
        height: 60px !important;
        padding: 0 24px !important;
        display: flex !important;
        align-items: center !important;
        justify-content: space-between !important;
        gap: 20px !important;
        background: var(--color-white, #fff) !important;
        border: 0 !important;
        border-bottom: 1px solid var(--color-gray-light, #e8eaf0) !important;
        border-radius: 0 !important;
        box-shadow: 0 1px 4px rgba(0, 0, 0, .05) !important;
      }
      .app-global-topbar .header-left,
      .app-global-topbar .header-right {
        display: flex !important;
        align-items: center !important;
        min-width: 0 !important;
      }
      .app-global-topbar .header-left { gap: 12px !important; }
      .app-global-topbar .header-right {
        gap: 16px !important;
        margin-left: auto !important;
        justify-content: flex-end !important;
      }
      .app-global-topbar .header-title {
        margin: 0 !important;
        color: var(--color-black, #1a1d23) !important;
        font-family: var(--font-primary, 'Montserrat', sans-serif) !important;
        font-size: 1.05rem !important;
        font-weight: 700 !important;
        line-height: 1.25 !important;
        white-space: nowrap !important;
        overflow: hidden !important;
        text-overflow: ellipsis !important;
      }
      .app-global-topbar .header-menu-btn {
        display: none !important;
        flex: 0 0 auto !important;
        padding: 4px !important;
        border: 0 !important;
        background: transparent !important;
        color: var(--color-black, #1a1d23) !important;
        cursor: pointer !important;
      }
      .app-global-topbar .app-global-header-date {
        color: var(--color-gray-dark, #6b7280) !important;
        font-size: .78rem !important;
        white-space: nowrap !important;
        text-transform: none !important;
      }
      .app-global-topbar .app-global-header-indicators {
        display: inline-flex !important;
        align-items: center !important;
        gap: 6px !important;
        padding: 3px 10px !important;
        border: 1px solid rgba(0, 226, 167, .2) !important;
        border-radius: 999px !important;
        background: rgba(0, 226, 167, .07) !important;
        white-space: nowrap !important;
      }
      .app-global-topbar .hind-item { display: inline-flex !important; align-items: center !important; gap: 4px !important; }
      .app-global-topbar .hind-label { color: #6b7280 !important; font-size: .68rem !important; font-weight: 600 !important; letter-spacing: .04em !important; text-transform: uppercase !important; opacity: .7 !important; }
      .app-global-topbar .hind-valor { font-size: .78rem !important; font-weight: 700 !important; }
      .app-global-topbar .hind-valor--usd { color: #27ae60 !important; }
      .app-global-topbar .hind-valor--uf { color: #2980b9 !important; }
      .app-global-topbar .hind-sep { color: #c7cbd6 !important; font-size: .65rem !important; }
      .app-global-topbar .app-legacy-header-date,
      .app-global-topbar .app-legacy-header-indicators,
      .app-global-topbar .header-user-chip,
      .app-global-topbar [class*="header-user"],
      .app-global-topbar [class*="user-chip"] {
        display: none !important;
      }
      .app-page-intro,
      .app-header-actions {
        display: flex;
        align-items: center;
        gap: 12px;
        flex-wrap: wrap;
        margin: 0 0 16px;
      }
      .app-page-intro { display: grid; gap: 3px; }
      .app-page-intro > * { margin: 0 !important; }
      .app-header-actions { justify-content: flex-end; }
      .app-global-topbar .notif-wrapper { position: relative !important; flex: 0 0 auto !important; }
      .app-global-topbar .notif-btn {
        position: relative !important;
        width: 38px !important;
        height: 38px !important;
        padding: 0 !important;
        border: 1px solid var(--color-gray-light, #e8eaf0) !important;
        border-radius: 10px !important;
        background: var(--color-white, #fff) !important;
        color: var(--color-gray-dark, #6b7280) !important;
        display: inline-flex !important;
        align-items: center !important;
        justify-content: center !important;
        cursor: pointer !important;
      }
      .app-global-topbar .notif-btn:hover { background: var(--color-gray-light, #f4f6fa) !important; }
      .app-global-topbar .notif-badge {
        position: absolute !important;
        top: -5px !important;
        right: -5px !important;
        min-width: 18px !important;
        height: 18px !important;
        padding: 0 4px !important;
        border: 2px solid #fff !important;
        border-radius: 999px !important;
        background: #dc2626 !important;
        color: #fff !important;
        font-size: .65rem !important;
        font-weight: 700 !important;
        line-height: 14px !important;
        text-align: center !important;
      }
      .app-global-topbar .notif-panel {
        position: absolute !important;
        top: calc(100% + 10px) !important;
        right: 0 !important;
        width: 340px !important;
        max-width: calc(100vw - 32px) !important;
        overflow: hidden !important;
        z-index: 500 !important;
        border: 1px solid var(--color-gray-light, #e8eaf0) !important;
        border-radius: 14px !important;
        background: #fff !important;
        box-shadow: 0 8px 32px rgba(0, 0, 0, .13) !important;
        opacity: 0 !important;
        pointer-events: none !important;
        transform: translateY(-6px) !important;
        transition: opacity .18s, transform .18s !important;
      }
      .app-global-topbar .notif-panel.notif-panel--open {
        opacity: 1 !important;
        pointer-events: auto !important;
        transform: translateY(0) !important;
      }
      .app-global-topbar .notif-panel-header {
        display: flex !important;
        align-items: center !important;
        justify-content: space-between !important;
        gap: 10px !important;
        padding: 12px 16px !important;
        border-bottom: 1px solid var(--color-gray-light, #e8eaf0) !important;
      }
      .app-global-topbar .notif-panel-title { font-size: .88rem !important; font-weight: 700 !important; }
      .app-global-topbar .notif-leer-todo {
        display: inline-flex !important;
        align-items: center !important;
        gap: 5px !important;
        padding: 4px 8px !important;
        border: 0 !important;
        border-radius: 6px !important;
        background: transparent !important;
        color: var(--color-primary-dark, #00a885) !important;
        font-size: .72rem !important;
        cursor: pointer !important;
      }
      .app-global-topbar .notif-lista {
        max-height: 340px !important;
        margin: 0 !important;
        padding: 0 !important;
        overflow-y: auto !important;
        list-style: none !important;
      }
      .app-global-topbar .notif-item {
        display: flex !important;
        align-items: flex-start !important;
        gap: 12px !important;
        padding: 12px 16px !important;
        border-bottom: 1px solid var(--color-gray-light, #e8eaf0) !important;
        background: rgba(0, 226, 167, .04) !important;
        cursor: pointer !important;
      }
      .app-global-topbar .notif-empty { padding: 2rem 1rem !important; text-align: center !important; color: #9ca3af !important; }
      .app-global-topbar .notif-content { flex: 1 !important; min-width: 0 !important; }
      .app-global-topbar .notif-icono { width: 34px !important; height: 34px !important; border-radius: 50% !important; display: inline-flex !important; align-items: center !important; justify-content: center !important; flex: 0 0 auto !important; }
      .app-global-topbar .notif-titulo { font-size: .82rem !important; font-weight: 700 !important; }
      .app-global-topbar .notif-msg { color: #6b7280 !important; font-size: .76rem !important; line-height: 1.4 !important; }
      .app-global-topbar .notif-fecha { margin-top: 4px !important; color: #9ca3af !important; font-size: .68rem !important; }
      .app-global-topbar .notif-dot { width: 7px !important; height: 7px !important; margin-top: 6px !important; border-radius: 50% !important; background: var(--color-primary, #00e2a7) !important; }
      .notif-toast-container {
        position: fixed !important;
        right: 24px !important;
        bottom: 24px !important;
        z-index: 9999 !important;
        display: flex !important;
        flex-direction: column !important;
        gap: 10px !important;
        pointer-events: none !important;
      }
      .notif-toast {
        display: flex !important;
        align-items: flex-start !important;
        gap: 12px !important;
        max-width: 320px !important;
        padding: 14px 16px !important;
        border: 1px solid var(--color-gray-light, #e8eaf0) !important;
        border-left: 4px solid var(--color-primary, #00e2a7) !important;
        border-radius: 12px !important;
        background: #fff !important;
        box-shadow: 0 8px 24px rgba(0, 0, 0, .13) !important;
        pointer-events: auto !important;
      }
      @media (max-width: 1100px) {
        .main-wrapper > .main-header.app-global-topbar {
          height: auto !important;
          min-height: 60px !important;
          padding: 10px 16px !important;
          flex-wrap: wrap !important;
        }
      }
      @media (max-width: 768px) {
        .main-wrapper > .main-header.app-global-topbar { gap: 8px 12px !important; }
        .app-global-topbar .header-left,
        .app-global-topbar .header-right { width: 100% !important; }
        .app-global-topbar .header-menu-btn { display: inline-flex !important; }
        .app-global-topbar .header-right {
          display: grid !important;
          grid-template-columns: minmax(0, 1fr) auto !important;
          gap: 8px 12px !important;
          justify-content: stretch !important;
        }
        .app-global-topbar .app-global-header-date { grid-column: 1 / -1 !important; }
        .app-global-topbar .app-global-header-indicators { display: inline-flex !important; width: auto !important; }
        .app-global-topbar .notif-wrapper { justify-self: end !important; }
        .app-global-topbar .notif-panel { right: -4px !important; }
        .notif-toast-container { right: 12px !important; left: 12px !important; bottom: 16px !important; }
        .sidebar {
          transform: translateX(-100%) !important;
          width: min(86vw, 280px) !important;
          max-width: 280px !important;
        }
        .sidebar.sidebar--collapsed {
          transform: translateX(-100%) !important;
          width: min(86vw, 280px) !important;
          max-width: 280px !important;
        }
        .sidebar.sidebar--collapsed .sidebar-brand,
        .sidebar.sidebar--collapsed .nav-label,
        .sidebar.sidebar--collapsed .user-info,
        .sidebar.sidebar--collapsed .btn-logout-text,
        .sidebar.sidebar--collapsed .nav-section-title,
        .sidebar.sidebar--collapsed .nav-module-label,
        .sidebar.sidebar--collapsed .nav-module-chevron,
        .sidebar.sidebar--collapsed .nav-module-lock {
          display: initial !important;
        }
        .sidebar.sidebar--collapsed .nav-subitems {
          display: none !important;
        }
        .sidebar.sidebar--collapsed .nav-module-btn,
        .sidebar.sidebar--collapsed .nav-item,
        .sidebar.sidebar--collapsed .sidebar-nav a {
          justify-content: flex-start !important;
          padding-inline: 10px !important;
        }
        .sidebar.sidebar--collapsed .nav-module-btn {
          width: 100% !important;
        }
        .sidebar.sidebar--collapsed .sidebar-header {
          gap: 8px !important;
          padding: 18px 12px 14px !important;
        }
        .sidebar.sidebar--collapsed .sidebar-user {
          justify-content: flex-start !important;
        }
        .sidebar.sidebar--collapsed .btn-logout {
          justify-content: flex-start !important;
        }
        .sidebar--collapsed ~ .main-wrapper,
        .sidebar--collapsed + .main-wrapper {
          margin-left: 0 !important;
        }
        .sidebar-toggle {
          display: grid !important;
          width: 36px !important;
          height: 36px !important;
          background: rgba(0, 226, 167, .16) !important;
          border-color: rgba(0, 226, 167, .35) !important;
        }
        .sidebar.sidebar--open,
        .sidebar.sidebar--mobile-open,
        .sidebar.mobile-open {
          transform: translateX(0) !important;
        }
        .main-wrapper,
        .main-wrapper--expanded {
          margin-left: 0 !important;
        }
      }
      @media (max-width: 560px) {
        .sidebar {
          width: min(90vw, 300px) !important;
        }
      }
    `;
    document.head.appendChild(style);
  }

  const SIDEBAR_OPEN_CLASSES = ['sidebar--open', 'sidebar--mobile-open', 'mobile-open'];

  const GLOBAL_INDICATORS_SCRIPT = '/src/assets/js/indicadores-header.js?v=1.1.2';
  const GLOBAL_NOTIFICATIONS_SCRIPT = '/src/modulo/ventas/dashboard/notificaciones-ui.js?v=2.1.1';

  function headerMenuMarkup() {
    return `<button class="header-menu-btn" id="headerMenuBtn" type="button" aria-label="Menú móvil">
      <svg xmlns="http://www.w3.org/2000/svg" width="22" height="22" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true">
        <line x1="4" x2="20" y1="6" y2="6"></line><line x1="4" x2="20" y1="12" y2="12"></line><line x1="4" x2="20" y1="18" y2="18"></line>
      </svg>
    </button>`;
  }

  function notificationsMarkup() {
    return `<div class="notif-wrapper" id="notifWrapper">
      <button class="notif-btn" id="notifBtn" type="button" aria-label="Notificaciones" aria-expanded="false" aria-haspopup="true">
        <svg xmlns="http://www.w3.org/2000/svg" width="20" height="20" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M18 8A6 6 0 0 0 6 8c0 7-3 9-3 9h18s-3-2-3-9"></path><path d="M13.73 21a2 2 0 0 1-3.46 0"></path></svg>
        <span class="notif-badge" id="notifBadge" style="display:none">0</span>
      </button>
      <div class="notif-panel" id="notifPanel" role="menu" aria-label="Panel de notificaciones">
        <div class="notif-panel-header"><span class="notif-panel-title">Notificaciones</span><button class="notif-leer-todo" id="notifLeerTodo" type="button" title="Marcar todas como leídas"><svg xmlns="http://www.w3.org/2000/svg" width="14" height="14" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round" aria-hidden="true"><path d="M20 6 9 17l-5-5"></path></svg>Marcar todo leído</button></div>
        <ul class="notif-lista" id="notifLista" role="list"><li class="notif-empty">Sin notificaciones nuevas</li></ul>
      </div>
    </div>`;
  }

  function ensureSharedScript(id, src, fragment) {
    if (document.getElementById(id) || document.querySelector(`script[src*="${fragment}"]`)) return;
    const script = document.createElement('script');
    script.id = id;
    script.src = src;
    document.head.appendChild(script);
  }

  function moveLegacyHeaderContent(headerLeft, headerRight, main) {
    if (!main) return;
    const descriptive = Array.from(headerLeft.querySelectorAll('p, .eyebrow'));
    if (descriptive.length) {
      let intro = main.querySelector(':scope > .app-page-intro');
      if (!intro) {
        intro = document.createElement('div');
        intro.className = 'app-page-intro';
        main.prepend(intro);
      }
      descriptive.forEach(node => intro.appendChild(node));
    }

    const standard = '.header-date, .header-indicadores, .notif-wrapper, .header-user-chip, [class*="header-user"], [class*="user-chip"]';
    const actions = Array.from(headerRight.children).filter(node => !node.matches(standard));
    if (actions.length) {
      let toolbar = main.querySelector(':scope > .app-header-actions');
      if (!toolbar) {
        toolbar = document.createElement('div');
        toolbar.className = 'app-header-actions';
        main.prepend(toolbar);
      }
      actions.forEach(node => toolbar.appendChild(node));
    }
  }

  function ensureGlobalTopbar(loadSharedScripts = true) {
    const wrapper = document.querySelector('.main-wrapper');
    const header = wrapper?.querySelector(':scope > .main-header');
    if (!wrapper || !header) return;

    inyectarEstilos();
    header.classList.add('app-global-topbar');
    let headerLeft = header.querySelector('.header-left');
    let headerRight = header.querySelector('.header-right');
    const main = wrapper.querySelector(':scope > .main-content, :scope > main');

    if (!headerLeft) {
      headerLeft = document.createElement('div');
      headerLeft.className = 'header-left';
      header.prepend(headerLeft);
    }
    if (!headerRight) {
      headerRight = document.createElement('div');
      headerRight.className = 'header-right';
      header.appendChild(headerRight);
    }

    let title = header.querySelector('.header-title');
    if (!title) {
      title = document.createElement('h1');
      title.className = 'header-title';
      title.textContent = document.title.replace(/^Texpro\s*[-—]\s*/i, '').trim() || 'Texpro';
      headerLeft.appendChild(title);
    }
    const documentLabel = document.title.replace(/^Texpro\s*[-—]\s*/i, '').trim();
    if (documentLabel.includes('/')) title.textContent = documentLabel.split('/').pop().trim();

    if (!header.querySelector('#headerMenuBtn')) headerLeft.insertAdjacentHTML('afterbegin', headerMenuMarkup());
    moveLegacyHeaderContent(headerLeft, headerRight, main);

    const legacyDate = headerRight.querySelector('#headerDate');
    if (legacyDate) legacyDate.classList.add('app-legacy-header-date');
    const legacyIndicators = headerRight.querySelector('#headerIndicadores');
    if (legacyIndicators) legacyIndicators.classList.add('app-legacy-header-indicators');

    const notification = headerRight.querySelector('#notifWrapper');
    if (!notification) headerRight.insertAdjacentHTML('beforeend', notificationsMarkup());
    const notificationNode = headerRight.querySelector('#notifWrapper');

    if (!headerRight.querySelector('#globalHeaderDate')) {
      const date = document.createElement('span');
      date.id = 'globalHeaderDate';
      date.className = 'header-date app-global-header-date';
      headerRight.insertBefore(date, notificationNode);
    }
    if (!headerRight.querySelector('#globalHeaderIndicadores')) {
      const indicators = document.createElement('span');
      indicators.id = 'globalHeaderIndicadores';
      indicators.className = 'header-indicadores app-global-header-indicators';
      indicators.setAttribute('aria-label', 'Indicadores económicos');
      indicators.innerHTML = '<span class="hind-label">USD</span><span class="hind-valor">—</span><span class="hind-sep" aria-hidden="true">|</span><span class="hind-label">UF</span><span class="hind-valor">—</span>';
      headerRight.insertBefore(indicators, notificationNode);
    }

    let favicon = document.querySelector('link[rel~="icon"]');
    if (!favicon) {
      favicon = document.createElement('link');
      favicon.rel = 'icon';
      document.head.appendChild(favicon);
    }
    favicon.type = 'image/jpg';
    favicon.href = '/src/assets/images/Isotipo-TEXPRO_fondo_blanco.png';
    if (!document.getElementById('notifToastContainer')) {
      const toast = document.createElement('div');
      toast.id = 'notifToastContainer';
      toast.className = 'notif-toast-container';
      toast.setAttribute('aria-live', 'polite');
      document.body.appendChild(toast);
    }

    if (loadSharedScripts) {
      ensureSharedScript('globalIndicatorsScript', GLOBAL_INDICATORS_SCRIPT, 'indicadores-header.js');
      ensureSharedScript('globalNotificationsScript', GLOBAL_NOTIFICATIONS_SCRIPT, 'notificaciones-ui.js');
    }
  }

  function isMobileViewport() {
    return window.matchMedia && window.matchMedia('(max-width: 768px)').matches;
  }

  function getSidebarElement() {
    return document.getElementById('sidebar');
  }

  function isSidebarOpen(sidebar) {
    return SIDEBAR_OPEN_CLASSES.some(className => sidebar?.classList.contains(className));
  }

  function ensureSidebarOverlay() {
    let overlay = document.getElementById('sidebarDrawerOverlay');
    if (!overlay) {
      overlay = document.createElement('div');
      overlay.id = 'sidebarDrawerOverlay';
      overlay.className = 'sidebar-drawer-overlay';
      overlay.setAttribute('aria-hidden', 'true');
      overlay.addEventListener('click', closeSidebarDrawer);
      document.body.appendChild(overlay);
    }
    return overlay;
  }

  function syncSidebarOverlay() {
    const sidebar = getSidebarElement();
    const overlay = ensureSidebarOverlay();
    const open = Boolean(sidebar && isMobileViewport() && isSidebarOpen(sidebar));

    overlay.classList.toggle('is-visible', open);
    overlay.setAttribute('aria-hidden', open ? 'false' : 'true');
    document.body.classList.toggle('sidebar-drawer-open', open);
  }

  function syncSidebarViewportState() {
    const sidebar = getSidebarElement();
    if (!sidebar) return;

    if (!isMobileViewport()) {
      SIDEBAR_OPEN_CLASSES.forEach(className => sidebar.classList.remove(className));
      applySidebarCollapsed(readSidebarCollapsed());
    } else {
      sidebar.classList.remove('sidebar--collapsed');
      document.querySelector('.main-wrapper')?.classList.remove('main-wrapper--expanded');
    }

    syncSidebarOverlay();
  }

  function readSidebarCollapsed() {
    try {
      return localStorage.getItem(SIDEBAR_COLLAPSED_KEY) === 'true';
    } catch {
      return false;
    }
  }

  function applySidebarCollapsed(collapsed, persist = false) {
    const sidebar = getSidebarElement();
    if (!sidebar || isMobileViewport()) return;
    const mainWrapper = document.querySelector('.main-wrapper');
    const toggle = document.getElementById('sidebarToggle');

    sidebar.classList.toggle('sidebar--collapsed', collapsed);
    mainWrapper?.classList.toggle('main-wrapper--expanded', collapsed);
    if (toggle) {
      toggle.setAttribute('aria-label', collapsed ? 'Expandir menú' : 'Contraer menú');
      toggle.setAttribute('aria-expanded', collapsed ? 'false' : 'true');
      toggle.classList.toggle('is-collapsed', collapsed);
      const path = toggle.querySelector('svg path');
      if (path) path.setAttribute('d', collapsed ? 'm9 18 6-6-6-6' : 'm15 18-6-6 6-6');
    }

    if (persist) {
      try {
        localStorage.setItem(SIDEBAR_COLLAPSED_KEY, String(collapsed));
      } catch {
        // El layout sigue funcionando aunque el almacenamiento esté bloqueado.
      }
    }
  }

  function closeSidebarDrawer() {
    const sidebar = getSidebarElement();
    if (!sidebar) return;
    SIDEBAR_OPEN_CLASSES.forEach(className => sidebar.classList.remove(className));
    syncSidebarViewportState();
  }

  function bindSidebarDrawerBehavior() {
    const sidebar = getSidebarElement();
    if (!sidebar || sidebar.dataset.drawerBound === '1') return;
    sidebar.dataset.drawerBound = '1';

    ensureSidebarOverlay();
    syncSidebarOverlay();

    const headerMenuButton = document.getElementById('headerMenuBtn');
    if (headerMenuButton && headerMenuButton.dataset.drawerBound !== '1') {
      headerMenuButton.dataset.drawerBound = '1';
      headerMenuButton.addEventListener('click', () => {
        if (!isMobileViewport()) return;
        sidebar.classList.toggle('sidebar--mobile-open');
        syncSidebarOverlay();
      });
    }

    const observer = new MutationObserver(() => {
      syncSidebarOverlay();
    });

    observer.observe(sidebar, { attributes: true, attributeFilter: ['class'] });

    window.addEventListener('resize', syncSidebarViewportState, { passive: true });
    document.addEventListener('keydown', event => {
      if (event.key === 'Escape') closeSidebarDrawer();
    });
    document.addEventListener('click', event => {
      if (!isMobileViewport()) return;
      if (event.target.closest('.sidebar .nav-subitem, .sidebar a.nav-subgroup-link')) {
        closeSidebarDrawer();
      }
    });
  }

  function bindSidebarToggleBehavior() {
    if (document.body.dataset.sidebarToggleBound === '1') return;
    document.body.dataset.sidebarToggleBound = '1';

    document.addEventListener('click', event => {
      const toggle = event.target.closest('#sidebarToggle');
      if (!toggle) return;

      event.preventDefault();
      event.stopImmediatePropagation();
      if (isMobileViewport()) {
        closeSidebarDrawer();
        return;
      }

      const sidebar = getSidebarElement();
      applySidebarCollapsed(!sidebar?.classList.contains('sidebar--collapsed'), true);
    }, true);
  }

  function renderGrupo(grupo, indicePermisos, abierto, panelId, esActivo) {
    const grupoTema = `nav-module--${normalizarTexto(grupo.nombre).toLowerCase().replace(/[^a-z0-9]+/g, '-') || 'default'}`;
    const configuracion = GROUP_SUBMENUS[grupo.nombre] || [];
    const codigosConfigurados = new Set(configuracion.flatMap(submenu => submenu.items.map(item => item.codigo)));
    const submenus = configuracion.map(submenu => ({
      ...submenu,
      items: submenu.items.map(definicion => {
        const item = grupo.items.find(candidato => candidato.codigo === definicion.codigo);
        return item ? { ...item, nombre: definicion.nombre || item.nombre } : null;
      }).filter(Boolean),
    })).filter(submenu => submenu.items.length);
    const itemsDirectos = grupo.items.filter(item => !codigosConfigurados.has(item.codigo));

    const renderItem = item => {
      const permitido = tienePermiso(item, indicePermisos);
      const href = permitido ? item.url : urlSinAcceso(item, rutaActual());
      const activo = esActivo(item);
      return `
        <a class="nav-subitem ${activo ? 'active' : ''} ${permitido ? '' : 'is-locked'}" href="${href}" title="${escapeHtml(item.nombre)}"${activo ? ' aria-current="page"' : ''}${permitido && item.url === GERENCIA_SAMPLE_CONTROL_URL ? ` data-menu-muestras="${escapeHtml(item.codigo)}"` : ''}>
          ${renderIconMarkup(item.icono, '•', 'nav-item-icon')}
          <span class="nav-label">${item.nombre}</span>
          ${permitido ? '' : '<span class="nav-module-lock" title="Sin acceso">🔒</span>'}
        </a>
      `;
    };

    const renderYearContainer = item => {
      const active = esActivo(item);
      const permitido = tienePermiso(item, indicePermisos);
      return `
        <div class="nav-subgroup ${active ? 'is-open' : ''}">
          <div class="nav-subgroup-row">
            <button class="nav-subgroup-link nav-subgroup-parent ${active ? 'active' : ''} ${permitido ? '' : 'is-locked'}" type="button" aria-expanded="${active ? 'true' : 'false'}">
              ${renderIconMarkup(item.icono || 'trophy', '•', 'nav-item-icon')}
              <span class="nav-label">Concurso de Ventas</span>
              ${permitido ? '' : '<span class="nav-module-lock" title="Sin acceso">🔒</span>'}
            </button>
            <button class="nav-subgroup-toggle" type="button" aria-label="Desplegar Concurso de Ventas" aria-expanded="${active ? 'true' : 'false'}">
              <span class="nav-module-chevron">▶</span>
            </button>
          </div>
          <div class="nav-subgroup-items">${renderItem(item)}</div>
        </div>
      `;
    };

    const renderSubmenu = submenu => {
      const submenuAbierto = submenu.items.some(esActivo);
      const destino = submenu.items[0];
      const permitido = submenu.items.some(item => tienePermiso(item, indicePermisos));
      const esConcurso = grupo.nombre === 'Gerencia' && submenu.id === 'comercial';
      return `
        <div class="nav-subgroup ${submenuAbierto ? 'is-open' : ''}">
          <div class="nav-subgroup-row">
            <button class="nav-subgroup-link nav-subgroup-parent ${submenuAbierto ? 'active' : ''} ${permitido ? '' : 'is-locked'}" type="button" aria-expanded="${submenuAbierto ? 'true' : 'false'}">
              ${renderIconMarkup(submenu.icono || destino.icono, '•', 'nav-item-icon')}
              <span class="nav-label">${submenu.nombre}</span>
              ${permitido ? '' : '<span class="nav-module-lock" title="Sin acceso">🔒</span>'}
            </button>
            <button class="nav-subgroup-toggle" type="button" aria-label="Desplegar ${submenu.nombre}" aria-expanded="${submenuAbierto ? 'true' : 'false'}">
              <span class="nav-module-chevron">▶</span>
            </button>
          </div>
          <div class="nav-subgroup-items">
            ${submenu.items.map(item => esConcurso && item.codigo === 'gerencia_concurso_ventas' ? renderYearContainer(item) : renderItem(item)).join('')}
          </div>
        </div>
      `;
    };

    return `
      <div class="nav-module ${grupoTema} ${abierto ? 'is-current is-open' : ''}">
        <button class="nav-module-btn ${abierto ? 'is-open' : ''}" type="button" aria-expanded="${abierto}" aria-controls="${panelId}" title="${escapeHtml(grupo.nombre)}">
          ${renderIconMarkup(grupo.icono || 'folder', '•', 'nav-module-icon')}
          <span class="nav-module-label">${grupo.nombre}</span>
          <span class="nav-module-chevron">▶</span>
        </button>
        <div class="nav-subitems" id="${panelId}">
          ${submenus.map(renderSubmenu).join('')}
          ${itemsDirectos.map(item => item.codigo === 'administracion_concurso_ventas' ? renderYearContainer(item) : renderItem(item)).join('')}
        </div>
      </div>
    `;
  }

  function renderSidebar(catalogo, indicePermisos) {
    const nav = document.getElementById('sidebarNav');
    if (!nav) return;

    const soloAccesosGerencia = indicePermisos.codigos.has('gerencia_control_muestras')
      && !indicePermisos.codigos.has('gerencia') && !indicePermisos.esAdmin;
    const visibles = catalogo.filter(menu => menu.codigo !== 'facturacion'
      && (!soloAccesosGerencia || menu.grupo !== 'Gerencia' || tienePermiso(menu, indicePermisos)));
    const grupos = agruparMenus(visibles);
    const accesosMuestras = visibles.filter(menu => menu.url === GERENCIA_SAMPLE_CONTROL_URL && tienePermiso(menu, indicePermisos));
    const claveMuestras = 'texpro_control_muestras_' + (indicePermisos.usuarioId ?? '');
    let muestrasElegido;
    if (rutaActual() === GERENCIA_SAMPLE_CONTROL_URL) {
      try { muestrasElegido = sessionStorage.getItem(claveMuestras); } catch {}
    }
    const muestrasActivo = accesosMuestras.find(menu => menu.codigo === muestrasElegido)
      || accesosMuestras.find(menu => menu.codigo === indicePermisos.area + '_control_muestras')
      || accesosMuestras.find(menu => menu.codigo === FACTURACION_SAMPLE_CONTROL) || accesosMuestras[0];
    const esActivo = item => itemActivo(item)
      && (item.url !== GERENCIA_SAMPLE_CONTROL_URL || item.codigo === muestrasActivo?.codigo);
    const activo = grupos.find(grupo => grupo.items.some(esActivo));
    const html = grupos.length ? `
      <span class="nav-section-title">MENÚ</span>
      ${grupos.map((grupo, indice) => renderGrupo(grupo, indicePermisos, grupo === activo, `sidebar-panel-${indice}`, esActivo)).join('')}
    ` : '<div class="nav-empty">Sin menús activos</div>';
    if (menuRenderizado === html) return;
    let scrollTop = null;
    if (document.body.matches('.notas-venta-page, .cotizaciones-module')) {
      scrollTop = nav.scrollTop;
      if (!menuRenderizado) {
        try { scrollTop = Number(sessionStorage.getItem('texpro_sidebar_scroll')) || 0; } catch {}
      }
    }
    menuRenderizado = html;
    nav.innerHTML = html;
    if (scrollTop !== null && nav.scrollTop !== scrollTop) nav.scrollTop = scrollTop;
    nav.querySelectorAll('[data-menu-muestras]').forEach(link => {
      link.addEventListener('click', () => {
        try { sessionStorage.setItem(claveMuestras, link.dataset.menuMuestras); } catch {}
      });
    });

    nav.querySelectorAll('button.nav-module-btn').forEach(btn => {
      btn.addEventListener('click', () => {
        const modulo = btn.closest('.nav-module');
        const sidebar = getSidebarElement();
        if (sidebar?.classList.contains('sidebar--collapsed')) {
          applySidebarCollapsed(false, true);
        }
        const open = !modulo.classList.contains('is-open');
        nav.querySelectorAll('.nav-module.is-open').forEach(anterior => {
          anterior.classList.remove('is-open');
          const control = anterior.querySelector('.nav-module-btn');
          control.classList.remove('is-open');
          control.setAttribute('aria-expanded', 'false');
        });
        modulo.classList.toggle('is-open', open);
        btn.classList.toggle('is-open', open);
        btn.setAttribute('aria-expanded', open ? 'true' : 'false');
        syncSidebarOverlay();
      });
    });

    nav.querySelectorAll('.nav-subgroup-toggle, .nav-subgroup-parent').forEach(btn => {
      btn.addEventListener('click', () => {
        const submenu = btn.closest('.nav-subgroup');
        const open = !submenu.classList.contains('is-open');
        submenu.classList.toggle('is-open', open);
        btn.parentElement.querySelectorAll('.nav-subgroup-toggle, .nav-subgroup-parent').forEach(control => {
          control.setAttribute('aria-expanded', open ? 'true' : 'false');
        });
      });
    });
  }

  function crearWidgetMensajeriaGlobal(data) {
    if (!FEATURE_FLAGS.mensajeria) return;
    if (normalizarUrl(window.location.pathname) === '/src/modulo/varios/mensajeria/index.html') return;
    if (document.getElementById('texproChatWidget')) return;

    const user = extraerUsuario(data);
    if (!user) return;
    if (!usuarioTieneAccesoMenu(user, 'mensajeria')) return;

    const styleId = 'texproChatWidgetStyles';
    if (!document.getElementById(styleId)) {
      const style = document.createElement('style');
      style.id = styleId;
      style.textContent = `
        .texpro-chat-widget {
          position: fixed;
          right: 18px;
          bottom: 18px;
          z-index: 2600;
          display: flex;
          flex-direction: column;
          align-items: flex-end;
          gap: 10px;
          pointer-events: none;
        }
        .texpro-chat-widget.is-open {
          pointer-events: auto;
        }
        .texpro-chat-launcher {
          display: inline-flex;
          align-items: center;
          gap: 8px;
          border: 0;
          border-radius: 999px;
          padding: 12px 14px;
          background: linear-gradient(135deg, #00e2a7, #13b8ff);
          color: #032e2c;
          font: inherit;
          font-weight: 800;
          box-shadow: 0 16px 32px rgba(0, 0, 0, .18);
          cursor: pointer;
          pointer-events: auto;
        }
        .texpro-chat-launcher--floating {
          position: fixed;
          right: 18px;
          bottom: 18px;
          z-index: 2600;
        }
        .texpro-chat-launcher--sidebar {
          width: 100%;
          justify-content: center;
          margin-top: 10px;
          padding-inline: 12px;
          box-shadow: 0 12px 24px rgba(0, 0, 0, .18);
        }
        .texpro-chat-launcher--sidebar .texpro-chat-launcher__label {
          flex: 1;
          text-align: left;
        }
        .texpro-chat-launcher--sidebar .texpro-chat-launcher__badge {
          margin-left: auto;
        }
        .texpro-chat-launcher strong {
          display: inline-flex;
          align-items: center;
          justify-content: center;
          min-width: 22px;
          height: 22px;
          padding: 0 6px;
          border-radius: 999px;
          background: rgba(255, 255, 255, .92);
          color: #0e5d57;
          font-size: .72rem;
          font-weight: 800;
        }
        .texpro-chat-panel {
          width: min(480px, calc(100vw - 24px));
          height: min(620px, calc(100vh - 32px));
          padding: 8px;
          box-sizing: border-box;
          background: rgba(255, 255, 255, .78);
          border-radius: 24px;
          box-shadow: 0 28px 70px rgba(10, 24, 38, .28);
          overflow: hidden;
          display: none;
          flex-direction: column;
        }
        .texpro-chat-widget.is-open .texpro-chat-panel { display: flex; }
        .texpro-chat-surface {
          width: 100%;
          height: 100%;
          min-height: 0;
          display: flex;
          flex-direction: column;
          background: #fff;
          border-radius: 18px;
          overflow: hidden;
          border: 1px solid rgba(19, 35, 61, .10);
          box-sizing: border-box;
        }
        .texpro-chat-head {
          display: flex;
          align-items: flex-start;
          justify-content: space-between;
          gap: 12px;
          padding: 14px 16px;
          background: linear-gradient(180deg, rgba(0, 226, 167, .10), rgba(0, 226, 167, 0));
          border-bottom: 1px solid rgba(19, 35, 61, .08);
        }
        .texpro-chat-head h3 { margin: 0; font-family: var(--font-display, 'Montserrat', sans-serif); font-size: 1rem; }
        .texpro-chat-head p { margin: 4px 0 0; font-size: .8rem; color: var(--color-text-muted, #5d6675); }
        .texpro-chat-head-actions { display:flex; gap:8px; align-items:center; }
        .texpro-chat-head-actions button {
          border:0; border-radius:12px; padding:8px 10px; background:rgba(0,0,0,.05); cursor:pointer; font:inherit;
        }
        .texpro-chat-tabs {
          display: inline-flex;
          gap: 6px;
          padding: 10px 12px 0;
        }
        .texpro-chat-tab {
          border: 0;
          background: rgba(0, 0, 0, .04);
          color: var(--color-text-muted, #5d6675);
          border-radius: 999px;
          padding: 8px 12px;
          font: inherit;
          font-size: .8rem;
          font-weight: 700;
          cursor: pointer;
        }
        .texpro-chat-tab.is-active { background: rgba(0, 226, 167, .14); color: var(--color-primary, #01696f); }
        .texpro-chat-search {
          display:flex; align-items:center; gap:8px;
          margin:10px 12px 0; padding:10px 12px; border-radius:14px; border:1px solid rgba(19,35,61,.08);
          background:#f8fbff;
        }
        .texpro-chat-search input { width:100%; border:0; outline:0; background:transparent; font:inherit; }
        .texpro-chat-body { min-height:0; flex:1; display:grid; grid-template-columns: 170px minmax(0, 1fr); }
        .texpro-chat-body { gap: 0; }
        .texpro-chat-list { min-height:0; overflow:auto; border-right:1px solid rgba(19,35,61,.08); background:rgba(248,251,255,.88); padding:8px; }
        .texpro-chat-list-item {
          width:100%; display:grid; grid-template-columns:auto 1fr auto; gap:10px; align-items:center;
          padding:10px 10px; border:0; border-radius:14px; background:transparent; text-align:left; cursor:pointer;
        }
        .texpro-chat-list-item:hover, .texpro-chat-list-item.is-active { background:#fff; box-shadow:0 8px 18px rgba(20,35,58,.06); }
        .texpro-chat-avatar {
          width:34px; height:34px; border-radius:50%; display:grid; place-items:center; font-size:.76rem; font-weight:800;
          color:#04312a; background:linear-gradient(135deg, rgba(8,211,168,.22), rgba(31,122,255,.10));
        }
        .texpro-chat-list-name { display:block; font-size:.84rem; font-weight:800; line-height:1.2; }
        .texpro-chat-list-sub { display:block; margin-top:2px; font-size:.72rem; color:var(--color-text-muted, #5d6675); }
        .texpro-chat-list-status {
          display:inline-flex; align-items:center; gap:6px; margin-top:4px; font-size:.7rem; font-weight:700; color:var(--color-text-muted, #5d6675);
        }
        .texpro-chat-list-badges {
          display:flex;
          flex-direction:column;
          align-items:flex-end;
          gap:6px;
          justify-self:end;
        }
        .texpro-chat-new-badge {
          display:inline-flex;
          align-items:center;
          justify-content:center;
          padding:6px 9px;
          border-radius:999px;
          background:rgba(8,211,168,.14);
          color:#0a6a5c;
          font-size:.69rem;
          font-weight:800;
          line-height:1;
          text-align:right;
        }
        .texpro-chat-list-item.has-new-message {
          border-color: rgba(8, 211, 168, 0.22);
          box-shadow: 0 0 0 1px rgba(8, 211, 168, 0.10), 0 10px 20px rgba(20,35,58,.06);
        }
        .texpro-chat-thread { min-height:0; display:grid; grid-template-rows:auto minmax(0, 1fr) auto; background:linear-gradient(180deg, rgba(255,255,255,.92), rgba(244,247,251,.98)); }
        .texpro-chat-thread,
        .texpro-chat-thread-head,
        .texpro-chat-messages,
        .texpro-chat-composer,
        .texpro-chat-body {
          min-width: 0;
        }
        .texpro-chat-thread {
          overflow: hidden;
        }
        .texpro-chat-thread-empty { min-height:100%; display:grid; place-items:center; text-align:center; padding:24px; color:var(--color-text-muted, #5d6675); }
        .texpro-chat-thread-head {
          padding:12px 14px; display:flex; align-items:center; justify-content:space-between; gap:10px;
          border-bottom:1px solid rgba(19,35,61,.08);
          flex-wrap: wrap;
        }
        .texpro-chat-thread-head h4 { margin:0; font-size:.92rem; }
        .texpro-chat-thread-head p { margin:2px 0 0; font-size:.76rem; color:var(--color-text-muted, #5d6675); }
        .texpro-chat-thread-status {
          display:inline-flex; align-items:center; gap:6px; margin-top:5px; font-size:.72rem; font-weight:700; color:var(--color-text-muted, #5d6675);
        }
        .texpro-chat-thread-actions { display:flex; gap:6px; flex-wrap:wrap; justify-content:flex-end; margin-left:auto; }
        .texpro-chat-thread-actions button {
          border:0; border-radius:10px; padding:7px 9px; background:rgba(0,0,0,.05); cursor:pointer; font:inherit; font-size:.78rem; flex:0 0 auto;
        }
        .texpro-chat-messages { min-height:0; overflow:auto; padding:12px; display:grid; gap:10px; align-content:start; }
        .texpro-chat-message {
          max-width:86%; min-width:0; padding:10px 11px; border-radius:16px; background:#fff; border:1px solid rgba(19,35,61,.08);
          box-shadow:0 10px 20px rgba(20,35,58,.05);
        }
        .texpro-chat-message.is-self { margin-left:auto; background:linear-gradient(180deg, rgba(0,226,167,.14), rgba(0,226,167,.08)); border-color:rgba(0,226,167,.18); }
        .texpro-chat-message strong { display:block; margin-bottom:4px; font-size:.78rem; }
        .texpro-chat-message p { margin:0; white-space:pre-wrap; line-height:1.38; font-size:.84rem; overflow-wrap:anywhere; }
        .texpro-chat-message small { display:block; margin-top:4px; font-size:.7rem; color:var(--color-text-muted, #5d6675); }
        .texpro-chat-composer { padding:12px; border-top:1px solid rgba(19,35,61,.08); background:rgba(255,255,255,.96); overflow:hidden; }
        .texpro-chat-composer textarea {
          width:100%; box-sizing:border-box; min-height:92px; resize:vertical; padding:12px 13px; border-radius:14px; border:1px solid rgba(19,35,61,.10);
          outline:0; font:inherit; background:#fff;
        }
        .texpro-chat-composer-actions {
          display:flex; align-items:center; justify-content:space-between; gap:10px; margin-top:8px; flex-wrap:wrap;
        }
        .texpro-chat-hint { font-size:.76rem; color:var(--color-text-muted, #5d6675); }
        .texpro-chat-composer-actions button {
          border:0; border-radius:12px; padding:9px 12px; background:linear-gradient(135deg, #00e2a7, #13b8ff); color:#032e2c;
          font:inherit; font-weight:800; cursor:pointer; flex:0 0 auto;
        }
        .texpro-chat-empty { padding:18px 12px; text-align:center; color:var(--color-text-muted, #5d6675); }
        .presence-dot {
          width:9px; height:9px; border-radius:999px; display:inline-block; flex:0 0 auto;
        }
        .presence-dot.is-online { background:#10b981; }
        .presence-dot.is-offline { background:#9ca3af; }
        @media (max-width: 640px) {
          .texpro-chat-launcher--sidebar { display: none !important; }
          .texpro-chat-launcher--floating { right:10px; bottom:10px; left:10px; width: auto; justify-content: center; }
          .texpro-chat-panel { width:100%; height:min(78vh, 680px); }
          .texpro-chat-body { grid-template-columns:1fr; }
          .texpro-chat-list { max-height:160px; border-right:0; border-bottom:1px solid rgba(19,35,61,.08); }
        }
        @media (min-width: 641px) {
          .texpro-chat-launcher--floating { display: none; }
        }
      `;
      document.head.appendChild(style);
    }

    const wrap = document.createElement('div');
    wrap.id = 'texproChatWidget';
    wrap.className = 'texpro-chat-widget';
    wrap.innerHTML = `
      <section class="texpro-chat-panel" data-chat-panel aria-hidden="true">
        <div class="texpro-chat-surface">
          <div class="texpro-chat-head">
            <div>
              <h3>Chat interno</h3>
              <p>Mensajes rápidos con tu equipo</p>
            </div>
            <div class="texpro-chat-head-actions">
              <button type="button" data-chat-open-full title="Abrir vista completa">↗</button>
              <button type="button" data-chat-close aria-label="Cerrar">×</button>
            </div>
          </div>
          <div class="texpro-chat-tabs" role="tablist" aria-label="Chat interno">
            <button type="button" class="texpro-chat-tab is-active" data-panel="usuarios" aria-selected="true">Usuarios</button>
            <button type="button" class="texpro-chat-tab" data-panel="chats" aria-selected="false">Chats</button>
          </div>
          <label class="texpro-chat-search">
            <span>⌕</span>
            <input type="search" data-chat-search placeholder="Buscar persona o chat" />
          </label>
          <div class="texpro-chat-body">
            <aside class="texpro-chat-list" data-chat-list>
              <div class="texpro-chat-empty">Cargando...</div>
            </aside>
            <section class="texpro-chat-thread" data-chat-thread>
              <div class="texpro-chat-thread-empty">
                <div>
                  <h4>Selecciona un usuario</h4>
                  <p>Elige una persona de la lista para abrir o retomar un chat.</p>
                </div>
              </div>
            </section>
          </div>
        </div>
      </section>
    `;
    document.body.appendChild(wrap);

    const sidebar = getSidebarElement();
    const launcherMarkup = () => `
      <span aria-hidden="true">💬</span>
      <span class="texpro-chat-launcher__label">Chat</span>
      <strong class="texpro-chat-launcher__badge" data-chat-badge style="display:none">0</strong>
    `;
    const floatingLauncher = document.createElement('button');
    floatingLauncher.type = 'button';
    floatingLauncher.className = 'texpro-chat-launcher texpro-chat-launcher--floating';
    floatingLauncher.setAttribute('aria-expanded', 'false');
    floatingLauncher.innerHTML = launcherMarkup();
    document.body.appendChild(floatingLauncher);

    let sidebarLauncher = null;
    if (sidebar) {
      sidebarLauncher = document.createElement('button');
      sidebarLauncher.type = 'button';
      sidebarLauncher.className = 'texpro-chat-launcher texpro-chat-launcher--sidebar';
      sidebarLauncher.setAttribute('aria-expanded', 'false');
      sidebarLauncher.innerHTML = launcherMarkup();
      const footer = sidebar.querySelector('.sidebar-footer');
      const logout = sidebar.querySelector('#btnLogout');
      if (footer) {
        footer.appendChild(sidebarLauncher);
      } else if (logout && logout.parentElement === sidebar) {
        sidebar.insertBefore(sidebarLauncher, logout);
      } else {
        sidebar.appendChild(sidebarLauncher);
      }
    }

    const chatState = {
      user,
      conversaciones: [],
      directorio: { usuarios: [], areas: [] },
      onlineUsers: new Set(),
      lastMessageIds: new Map(),
      drafts: new Map(),
      conversacionActivaId: null,
      mensajesActivos: [],
      panelActivo: 'usuarios',
      search: '',
      opened: false,
      loading: false,
      activeRefreshTimer: null,
    };

    const refs = {
      wrap,
      toggles: [floatingLauncher, sidebarLauncher].filter(Boolean),
      badges: [floatingLauncher, sidebarLauncher]
        .filter(Boolean)
        .map(button => button.querySelector('[data-chat-badge]'))
        .filter(Boolean),
      panel: wrap.querySelector('[data-chat-panel]'),
      close: wrap.querySelector('[data-chat-close]'),
      full: wrap.querySelector('[data-chat-open-full]'),
      tabs: wrap.querySelectorAll('.texpro-chat-tab'),
      search: wrap.querySelector('[data-chat-search]'),
      list: wrap.querySelector('[data-chat-list]'),
      thread: wrap.querySelector('[data-chat-thread]'),
    };

    function chatApi(path, options = {}) {
      const headers = {
        'Content-Type': 'application/json',
        ...(options.headers || {}),
      };
      const token = localStorage.getItem('token');
      if (token) headers.Authorization = `Bearer ${token}`;

      return fetch(`/api/mensajeria${path}`, {
        ...options,
        headers,
      }).then(async res => {
        const payload = await res.json().catch(() => null);
        if (!res.ok || payload?.ok === false) {
          throw new Error(payload?.error || `Error HTTP ${res.status}`);
        }
        return payload;
      });
    }

    function chatInitials(name) {
      return String(name || '?')
        .split(/\s+/)
        .filter(Boolean)
        .slice(0, 2)
        .map(part => part[0].toUpperCase())
        .join('') || '?';
    }

    function chatFormatDateTime(value) {
      if (!value) return '';
      try {
        return new Intl.DateTimeFormat('es-CL', { day: '2-digit', month: 'short', hour: '2-digit', minute: '2-digit' }).format(new Date(value));
      } catch {
        return String(value);
      }
    }

    function chatEscape(value) {
      return String(value ?? '')
        .replace(/&/g, '&amp;')
        .replace(/</g, '&lt;')
        .replace(/>/g, '&gt;')
        .replace(/"/g, '&quot;')
        .replace(/'/g, '&#39;');
    }

    function chatNormalize(value) {
      return String(value || '').trim().toLowerCase().normalize('NFD').replace(/[\u0300-\u036f]/g, '');
    }

    function setBadge(total) {
      refs.badges.forEach(badge => {
        if (total > 0) {
          badge.textContent = total > 99 ? '99+' : String(total);
          badge.style.display = 'inline-flex';
        } else {
          badge.style.display = 'none';
        }
      });
    }

    function conversationTitle(conversation) {
      if (conversation?.titulo) return conversation.titulo;
      const other = (conversation?.participantes || []).find(part => Number(part.usuario_id) !== Number(chatState.user?.id));
      return other?.usuario?.nombre || 'Conversación directa';
    }

    function conversationSubtitle(conversation) {
      const participantes = (conversation?.participantes || []).map(part => part.usuario?.nombre).filter(Boolean);
      return participantes.filter(name => name !== chatState.user?.nombre).join(' · ') || 'Mensaje directo';
    }

    function conversationSnippet(conversation) {
      if (!conversation?.ultimo_mensaje) return 'Sin mensajes todavía';
      const prefix = Number(conversation.ultimo_mensaje.remitente_id) === Number(chatState.user?.id) ? 'Tú: ' : '';
      return `${prefix}${conversation.ultimo_mensaje.cuerpo}`;
    }

    function conversationNewMessageLabel(conversation) {
      const unread = Number(conversation?.no_leidos || 0);
      if (!unread || !conversation?.ultimo_mensaje) return '';
      const sender = conversation.ultimo_mensaje.remitente_nombre || 'Usuario';
      return unread === 1 ? `Nuevo de ${sender}` : `${unread} nuevos de ${sender}`;
    }

    function normalizeUserId(value) {
      const parsed = Number(value);
      return Number.isFinite(parsed) && parsed > 0 ? parsed : null;
    }

    function isUserOnline(userId) {
      const normalized = normalizeUserId(userId);
      return normalized ? chatState.onlineUsers.has(normalized) : false;
    }

    function setOnlineUsers(ids = []) {
      chatState.onlineUsers = new Set((Array.isArray(ids) ? ids : []).map(normalizeUserId).filter(Boolean));
    }

    function conversationPresenceInfo(conversation) {
      if (!conversation) return { online: false, label: 'Desconectado' };
      const peer = (conversation.participantes || []).find(part => Number(part.usuario_id) !== Number(chatState.user?.id));
      const online = peer ? isUserOnline(peer.usuario_id) : false;
      return { online, label: online ? 'En línea' : 'Desconectado' };
    }

    function showIncomingMessageToast(conversation, message) {
      const notifier = window.GICOTEXRealtime?.showToast;
      if (typeof notifier !== 'function') return;
      const sender = message?.remitente_nombre || 'Usuario';
      const title = `Nuevo mensaje de ${sender}`;
      const body = `${conversationTitle(conversation)}: ${String(message?.cuerpo || '').slice(0, 120)}`;
      notifier(title, body);
    }

    function rememberConversationLastMessage(conversationId, messages = []) {
      const id = Number(conversationId);
      const latest = Array.isArray(messages) && messages.length ? messages[messages.length - 1] : null;
      const latestId = Number(latest?.id || 0);
      if (id > 0 && latestId > 0) {
        chatState.lastMessageIds.set(id, latestId);
      }
      return latest;
    }

    function directConversationForUser(userId) {
      return chatState.conversaciones.find(conversation => {
        if (conversation.tipo !== 'directa') return false;
        const participants = conversation.participantes || [];
        const hasSelf = participants.some(part => Number(part.usuario_id) === Number(chatState.user?.id));
        const hasTarget = participants.some(part => Number(part.usuario_id) === Number(userId));
        return hasSelf && hasTarget;
      }) || null;
    }

    function openWidget(open = true) {
      chatState.opened = open;
      wrap.classList.toggle('is-open', open);
      refs.panel.hidden = !open;
      refs.toggles.forEach(toggle => toggle.setAttribute('aria-expanded', open ? 'true' : 'false'));
      refs.panel.setAttribute('aria-hidden', open ? 'false' : 'true');
      if (open) loadData();
    }

    function renderTabs() {
      refs.tabs.forEach(button => {
        const active = button.dataset.panel === chatState.panelActivo;
        button.classList.toggle('is-active', active);
        button.setAttribute('aria-selected', active ? 'true' : 'false');
      });
    }

    function renderList() {
      const term = chatNormalize(chatState.search);

      if (chatState.panelActivo === 'usuarios') {
        const usuarios = chatState.directorio.usuarios.filter(usuario => {
          if (!term) return true;
          return [usuario.nombre, usuario.email, usuario.area].map(chatNormalize).join(' ').includes(term);
        });

        refs.list.innerHTML = usuarios.length ? usuarios.map(usuario => {
          const active = Number(directConversationForUser(usuario.id)?.id) === Number(chatState.conversacionActivaId);
          const online = isUserOnline(usuario.id);
          return `
            <button type="button" class="texpro-chat-list-item ${active ? 'is-active' : ''}" data-user-id="${usuario.id}">
              <div class="texpro-chat-avatar">${chatInitials(usuario.nombre)}</div>
              <div>
                <span class="texpro-chat-list-name">${chatEscape(usuario.nombre)}</span>
                <span class="texpro-chat-list-sub">${chatEscape(usuario.area || 'Sin área')}</span>
                <span class="texpro-chat-list-status">
                  <span class="presence-dot ${online ? 'is-online' : 'is-offline'}" aria-hidden="true"></span>
                  <span>${online ? 'En línea' : 'Desconectado'}</span>
                </span>
              </div>
            </button>
          `;
        }).join('') : '<div class="texpro-chat-empty">No hay usuarios para mostrar.</div>';

        refs.list.querySelectorAll('[data-user-id]').forEach(button => {
          button.addEventListener('click', () => {
            const usuario = chatState.directorio.usuarios.find(item => Number(item.id) === Number(button.dataset.userId));
            if (usuario) openOrCreateDirectChat(usuario);
          });
        });
        return;
      }

      const conversaciones = chatState.conversaciones.filter(conversation => {
        if (!term) return true;
        return [conversationTitle(conversation), conversationSubtitle(conversation), conversationSnippet(conversation)]
          .map(chatNormalize)
          .join(' ')
          .includes(term);
      });

      refs.list.innerHTML = conversaciones.length ? conversaciones.map(conversation => {
        const active = Number(conversation.id) === Number(chatState.conversacionActivaId);
        const presence = conversationPresenceInfo(conversation);
        const newLabel = conversationNewMessageLabel(conversation);
        return `
          <button type="button" class="texpro-chat-list-item ${active ? 'is-active' : ''} ${newLabel ? 'has-new-message' : ''}" data-conversation-id="${conversation.id}">
            <div class="texpro-chat-avatar">${chatInitials(conversationTitle(conversation))}</div>
            <div>
              <span class="texpro-chat-list-name">${chatEscape(conversationTitle(conversation))}</span>
              <span class="texpro-chat-list-sub">${chatEscape(conversationSubtitle(conversation))}</span>
              <span class="texpro-chat-list-status">
                <span class="presence-dot ${presence.online ? 'is-online' : 'is-offline'}" aria-hidden="true"></span>
                <span>${chatEscape(presence.label)}</span>
              </span>
            </div>
            <div class="texpro-chat-list-badges">
              ${newLabel ? `<span class="texpro-chat-new-badge">${chatEscape(newLabel)}</span>` : ''}
            </div>
          </button>
        `;
      }).join('') : '<div class="texpro-chat-empty">No hay chats para mostrar.</div>';

      refs.list.querySelectorAll('[data-conversation-id]').forEach(button => {
        button.addEventListener('click', () => openConversation(button.dataset.conversationId));
      });
    }

    function renderThread() {
      const previousThread = refs.thread.querySelector('.texpro-chat-messages');
      const previousScrollTop = previousThread ? previousThread.scrollTop : 0;
      const activeInput = refs.thread.querySelector('[data-chat-input]');
      const previousDraft = activeInput ? String(activeInput.value || '') : '';
      const activeConversationId = Number(chatState.conversacionActivaId || 0);
      if (activeConversationId > 0) {
        chatState.drafts.set(activeConversationId, previousDraft);
      }

      if (!chatState.conversacionActivaId) {
        refs.thread.innerHTML = `
          <div class="texpro-chat-thread-empty">
            <div>
              <h4>No hay chat abierto</h4>
              <p>Selecciona un usuario o un chat reciente.</p>
            </div>
          </div>
        `;
        return;
      }

      const conversation = chatState.conversaciones.find(item => Number(item.id) === Number(chatState.conversacionActivaId));
      if (!conversation) return;

      const archivada = Boolean(conversation.archivada);
      const silenciada = Boolean(conversation.silenciada);
      const draftValue = chatState.drafts.get(Number(chatState.conversacionActivaId)) || '';
      refs.thread.innerHTML = `
        <div class="texpro-chat-thread-head">
          <div class="texpro-chat-thread-actions">
            <button type="button" data-chat-flag="silenciar">${silenciada ? 'Activar' : 'Silenciar'}</button>
            <button type="button" data-chat-flag="archivar">${archivada ? 'Desarchivar' : 'Archivar'}</button>
          </div>
        </div>
        <div class="texpro-chat-messages">
          ${chatState.mensajesActivos.length ? chatState.mensajesActivos.map(message => {
            const self = Number(message.remitente_id) === Number(chatState.user?.id);
            return `
              <article class="texpro-chat-message ${self ? 'is-self' : ''}">
                <strong>${self ? 'Tú' : chatEscape(message.remitente_nombre || 'Usuario')}</strong>
                <p>${chatEscape(message.cuerpo)}</p>
                <small>${chatEscape(chatFormatDateTime(message.created_at))}</small>
              </article>
            `;
          }).join('') : '<div class="texpro-chat-empty">Aún no hay mensajes.</div>'}
        </div>
        <form class="texpro-chat-composer" data-chat-composer>
          <textarea data-chat-input rows="3" placeholder="Escribe un mensaje...">${chatEscape(draftValue)}</textarea>
          <div class="texpro-chat-composer-actions">
            <span class="texpro-chat-hint">${archivada ? 'El chat está archivado, pero puedes responder.' : 'Listo para responder.'}</span>
            <button type="submit">Enviar</button>
          </div>
        </form>
      `;

      const nextInput = refs.thread.querySelector('[data-chat-input]');
      const nextMessages = refs.thread.querySelector('.texpro-chat-messages');
      if (nextInput && draftValue) {
        nextInput.value = draftValue;
      }
      if (nextInput && document.activeElement === activeInput) {
        nextInput.focus({ preventScroll: true });
        try {
          nextInput.setSelectionRange(draftValue.length, draftValue.length);
        } catch {
          // No-op: some browsers may not allow selection restore immediately.
        }
      }
      if (nextMessages) {
        nextMessages.scrollTop = previousScrollTop;
      }

      refs.thread.querySelector('[data-chat-composer]')?.addEventListener('submit', async event => {
        event.preventDefault();
        const input = refs.thread.querySelector('[data-chat-input]');
        const body = String(input?.value || '').trim();
        if (!body) return;
        try {
          await chatApi(`/conversaciones/${chatState.conversacionActivaId}/mensajes`, {
            method: 'POST',
            body: JSON.stringify({ cuerpo: body }),
          });
          if (input) input.value = '';
          chatState.drafts.delete(Number(chatState.conversacionActivaId));
          await loadConversationMessages(chatState.conversacionActivaId);
          await loadConversations();
        } catch (error) {
          alert(error.message);
        }
      });

      refs.thread.querySelector('[data-chat-input]')?.addEventListener('keydown', event => {
        if (event.key !== 'Enter' || event.shiftKey) return;
        event.preventDefault();
        refs.thread.querySelector('[data-chat-composer]')?.requestSubmit();
      });
      refs.thread.querySelector('[data-chat-input]')?.addEventListener('input', event => {
        if (!chatState.conversacionActivaId) return;
        chatState.drafts.set(Number(chatState.conversacionActivaId), String(event.target.value || ''));
      });

      refs.thread.querySelector('[data-chat-flag="silenciar"]')?.addEventListener('click', async () => {
        try {
          await chatApi(`/conversaciones/${chatState.conversacionActivaId}/silenciar`, {
            method: 'PATCH',
            body: JSON.stringify({ silenciada: !silenciada }),
          });
          await loadConversationMessages(chatState.conversacionActivaId);
          await loadConversations();
        } catch (error) {
          alert(error.message);
        }
      });

      refs.thread.querySelector('[data-chat-flag="archivar"]')?.addEventListener('click', async () => {
        try {
          await chatApi(`/conversaciones/${chatState.conversacionActivaId}/archivar`, {
            method: 'PATCH',
            body: JSON.stringify({ archivada: !archivada }),
          });
          await loadConversationMessages(chatState.conversacionActivaId);
          await loadConversations();
        } catch (error) {
          alert(error.message);
        }
      });
    }

    async function loadUnread(renovar = false) {
      try {
        const data = window.GICOTEXLecturas
          ? await window.GICOTEXLecturas.leer('/api/mensajeria/no-leidos', {renovar})
          : await chatApi('/no-leidos');
        if (!data) return;
        setBadge(Number(data?.data?.total || 0));
      } catch {
        setBadge(0);
      }
    }

    async function loadPresence() {
      try {
        const data = await chatApi('/usuarios-online');
        setOnlineUsers(data?.online || data?.data?.online || []);
        renderList();
        renderThread();
      } catch {
        setOnlineUsers([]);
        renderList();
        renderThread();
      }
    }

    async function loadDirectory() {
      const data = await chatApi('/directorio');
      chatState.directorio = data?.data || { usuarios: [], areas: [] };
    }

    async function loadConversations() {
      const data = await chatApi('/conversaciones');
      chatState.conversaciones = Array.isArray(data?.data) ? data.data : [];
      chatState.conversaciones.forEach(conversation => {
        const latestId = Number(conversation?.ultimo_mensaje?.id || 0);
        if (latestId > 0) {
          chatState.lastMessageIds.set(Number(conversation.id), latestId);
        }
      });
      renderList();
      renderThread();
    }

    async function handleRealtimeChatEvent(payload = {}) {
      const conversationId = Number(payload.conversacion_id || payload?.mensaje?.conversacion_id || payload?.conversacion?.id || 0);
      if (!conversationId) {
        await loadConversations();
        await loadUnread();
        return;
      }

      await loadConversations();
      if (Number(chatState.conversacionActivaId) === conversationId) {
        const draftInput = refs.thread.querySelector('[data-chat-input]');
        if (document.activeElement !== draftInput && !String(draftInput?.value || '').trim()) {
          await loadConversationMessages(conversationId);
        }
      }
      await loadUnread();
    }

    async function handleRealtimePresenceUpdate(payload = {}) {
      const userId = normalizeUserId(payload?.usuario_id);
      if (!userId) return;
      if (payload.online) {
        chatState.onlineUsers.add(userId);
      } else {
        chatState.onlineUsers.delete(userId);
      }
      renderList();
      renderThread();
    }

    async function loadConversationMessages(conversationId) {
      if (!conversationId) return;
      const data = await chatApi(`/conversaciones/${conversationId}/mensajes`);
      chatState.conversacionActivaId = Number(conversationId);
      const mensajes = Array.isArray(data?.data?.mensajes) ? data.data.mensajes : [];
      const conversation = data?.data?.conversacion || chatState.conversaciones.find(item => Number(item.id) === Number(conversationId));
      const previousLastId = Number(chatState.lastMessageIds.get(Number(conversationId)) || 0);
      const latest = rememberConversationLastMessage(conversationId, mensajes);
      chatState.mensajesActivos = mensajes;
      renderList();
      renderThread();
      if (latest && previousLastId > 0 && Number(latest.id || 0) > previousLastId && Number(latest.remitente_id) !== Number(chatState.user?.id)) {
        showIncomingMessageToast(conversation || {}, latest);
      }
      const lectura = await chatApi(`/conversaciones/${conversationId}/leido`, { method: 'PATCH' }).catch(() => null);
      if (lectura && Number(lectura.data?.ultimo_leido_mensaje_id) !== Number(conversation?.ultimo_leido_mensaje_id || 0)) {
        await loadUnread(true);
      }
    }

    async function openConversation(conversationId) {
      openWidget(true);
      chatState.panelActivo = 'chats';
      renderTabs();
      await loadConversationMessages(conversationId);
    }

    async function openOrCreateDirectChat(usuario) {
      try {
        const response = await chatApi('/conversaciones', {
          method: 'POST',
          body: JSON.stringify({ tipo: 'directa', usuario_id: usuario.id }),
        });
        const conversationId = response?.data?.id;
        if (!conversationId) throw new Error('No se pudo abrir el chat.');
        openWidget(true);
        chatState.panelActivo = 'chats';
        renderTabs();
        await loadConversations();
        await loadConversationMessages(conversationId);
      } catch (error) {
        alert(error.message);
      }
    }

    async function loadData() {
      if (chatState.loading) return;
      chatState.loading = true;
      try {
        await loadDirectory();
        await loadConversations();
        await loadPresence();
        await loadUnread();
        renderTabs();
      } catch (error) {
        refs.list.innerHTML = `<div class="texpro-chat-empty">${chatEscape(error.message || 'No se pudo cargar el chat')}</div>`;
      } finally {
        chatState.loading = false;
      }
    }

    function startActiveConversationAutoRefresh() {
      if (chatState.activeRefreshTimer) {
        clearInterval(chatState.activeRefreshTimer);
      }

      chatState.activeRefreshTimer = setInterval(() => {
        if (!chatState.conversacionActivaId) return;
        if (document.hidden) return;
        const draftInput = refs.thread.querySelector('[data-chat-input]');
        if (document.activeElement === draftInput) return;
        if (String(draftInput?.value || '').trim()) return;
        loadConversationMessages(chatState.conversacionActivaId).catch(() => {});
      }, 3500);
    }

    window.GICOTEXMensajeriaWidgetRealtime = {
      publicarNoLeidos: setBadge,
      refreshConversations: () => loadConversations(),
      refreshUnreadBadge: () => loadUnread(),
      refreshPresence: () => loadPresence(),
      refreshActiveConversation: () => (chatState.conversacionActivaId
        ? (() => {
          const draftInput = refs.thread.querySelector('[data-chat-input]');
          if (document.activeElement === draftInput || String(draftInput?.value || '').trim()) {
            return Promise.resolve();
          }
          return loadConversationMessages(chatState.conversacionActivaId);
        })()
        : Promise.resolve()),
      handleRealtimeChatEvent,
      handleRealtimePresenceEvent: handleRealtimePresenceUpdate,
      getActiveConversationId: () => chatState.conversacionActivaId,
    };

    refs.toggles.forEach(toggle => toggle.addEventListener('click', () => openWidget(!chatState.opened)));
    refs.close.addEventListener('click', () => openWidget(false));
    refs.full.addEventListener('click', () => {
      window.location.href = '/src/modulo/varios/mensajeria/index.html';
    });
    refs.search.addEventListener('input', event => {
      chatState.search = event.target.value || '';
      renderList();
    });
    refs.tabs.forEach(button => {
      button.addEventListener('click', () => {
        chatState.panelActivo = button.dataset.panel;
        renderTabs();
        renderList();
      });
    });

    openWidget(false);
    loadData();
    startActiveConversationAutoRefresh();
    window.addEventListener('focus', () => {
      if (!window.GICOTEXLecturas) {
        loadUnread();
        loadPresence();
      }
      if (chatState.conversacionActivaId) {
        const draftInput = refs.thread.querySelector('[data-chat-input]');
        if (document.activeElement !== draftInput && !String(draftInput?.value || '').trim()) {
          loadConversationMessages(chatState.conversacionActivaId).catch(() => {});
        }
      }
    }, { passive: true });
    setInterval(() => { if (!window.GICOTEXLecturas) loadUnread(); }, 20000);
  }

  async function obtenerContextoSidebar() {
    try {
      const token = obtenerTokenSesion();
      if (!token) return null;

      const res = await fetch('/api/auth/me', {
        headers: { Authorization: `Bearer ${token}` },
      });
      if (res.status === 401 && window.TexproSession) return window.TexproSession.handleUnauthorized();

      const contentType = String(res.headers.get('content-type') || '').toLowerCase();
      const raw = await res.text().catch(() => '');
      let data = null;
      if (raw.trim()) {
        if (contentType.includes('application/json') || /^[\[{]/.test(raw.trim())) {
          try {
            data = JSON.parse(raw);
          } catch {
            data = null;
          }
        }
      }

      if (!res.ok) {
        return {
          ok: false,
          error: data?.error || `HTTP ${res.status}`,
          data,
        };
      }

      if (!data || typeof data !== 'object') {
        return {
          ok: false,
          error: 'Respuesta no JSON desde /api/auth/me',
          data: null,
        };
      }

      return data;
    } catch (err) {
      console.warn('[app-sidebar] No se pudo obtener usuario:', err.message);
      return null;
    }
  }

  async function cargarSidebarDesdeSesion() {
    const nav = document.getElementById('sidebarNav');
    const data = await obtenerContextoSidebar();
    const usuario = data?.ok === false ? null : extraerUsuario(data);
    if (!usuario) {
      const aviso = obtenerTokenSesion() ? 'Sesión no disponible' : 'Sin sesión activa';
      menuRenderizado = '';
      if (nav) nav.innerHTML = `<div class="nav-empty">${aviso}</div>`;
      renderUsuarioSidebarConEstado(null, aviso);
      return null;
    }

    const indicePermisos = crearIndicePermisos(usuario);
    const catalogo = construirCatalogo(extraerCatalogo(data), indicePermisos.esJefatura);
    validarAccesoPaginaActual(catalogo, usuario, indicePermisos);
    renderUsuarioSidebarConEstado(usuario);
    renderSidebar(catalogo, indicePermisos);
    crearWidgetMensajeriaGlobal(data);
    ensureRealtimeClientLoaded();
    return data;
  }

  async function init() {
    const nav = document.getElementById('sidebarNav');
    nav?.setAttribute('aria-busy', 'true');
    inyectarEstilos();
    ensureGlobalTopbar();
    bindSidebarDrawerBehavior();
    bindSidebarToggleBehavior();
    syncSidebarViewportState();

    const logoutBtn = document.getElementById('btnLogout');
    if (logoutBtn && !logoutBtn.dataset.bound) {
      logoutBtn.addEventListener('click', event => {
        event.preventDefault();
        cerrarSesion();
      });
      logoutBtn.dataset.bound = '1';
    }

    let context = null;
    try {
      context = await cargarSidebarDesdeSesion();
    } catch (err) {
      console.warn('[app-sidebar] Error al inicializar el sidebar:', err?.message || err);
      renderUsuarioSidebarConEstado(null, 'Sesión no disponible');
    } finally {
      nav?.removeAttribute('aria-busy');
      resolveSidebarReady(context);
    }
  }

  window.addEventListener('texpro:auth-updated', () => {
    cargarSidebarDesdeSesion().catch(err => {
      console.warn('[app-sidebar] No se pudo refrescar el sidebar:', err.message);
    });
  });
  window.addEventListener('pagehide', () => {
    const nav = document.getElementById('sidebarNav');
    if (!nav || !menuRenderizado) return;
    try { sessionStorage.setItem('texpro_sidebar_scroll', String(nav.scrollTop)); } catch {}
  });

  if (document.readyState === 'loading') {
    ensureGlobalTopbar(false);
    document.addEventListener('DOMContentLoaded', init);
  } else {
    init();
  }
})();

