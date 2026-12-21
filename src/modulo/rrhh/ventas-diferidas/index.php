<!doctype html>
<html lang="es">
<head>
  <meta charset="utf-8">
  <meta name="viewport" content="width=device-width, initial-scale=1">
  <title>Ventas Diferidas | TEXPRO</title>
  <link rel="preconnect" href="https://fonts.googleapis.com">
  <link rel="preconnect" href="https://fonts.gstatic.com" crossorigin>
  <link rel="stylesheet" href="https://fonts.googleapis.com/css2?family=Montserrat:wght@400;500;600;700&amp;family=Open+Sans:wght@400;500;600&amp;display=swap">
  <link rel="stylesheet" href="../../../assets/styles/tokens.css?v=2.3.1">
  <link rel="stylesheet" href="../../ventas/dashboard/dashboard.css?v=2.4.14">
  <link rel="stylesheet" href="ventas-diferidas.css">
</head>
<body>
  <aside class="sidebar" id="sidebar">
    <div class="sidebar-header">
      <img src="../../../assets/images/Isotipo-TEXPRO_fondo_blanco.png" alt="Texpro" class="sidebar-logo" onerror="this.style.display='none'" />
      <span class="sidebar-brand">TEXPRO</span>
      <button class="sidebar-toggle" id="sidebarToggle" aria-label="Colapsar menú">
        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="m15 18-6-6 6-6"/></svg>
      </button>
    </div>
    <nav class="sidebar-nav" id="sidebarNav"></nav>
    <div class="sidebar-footer">
      <div class="sidebar-user">
        <div class="user-avatar" id="userAvatar">T</div>
        <div class="user-info">
          <span class="user-name" id="userName">Cargando...</span>
          <span class="user-area" id="userArea"></span>
        </div>
      </div>
      <button class="btn-logout" id="btnLogout" title="Cerrar sesión">
        <svg xmlns="http://www.w3.org/2000/svg" width="18" height="18" viewBox="0 0 24 24" fill="none" stroke="currentColor" stroke-width="2" stroke-linecap="round" stroke-linejoin="round"><path d="M9 21H5a2 2 0 0 1-2-2V5a2 2 0 0 1 2-2h4"/><polyline points="16 17 21 12 16 7"/><line x1="21" x2="9" y1="12" y2="12"/></svg>
        <span class="btn-logout-text">Cerrar sesión</span>
      </button>
    </div>
  </aside>
  <div class="main-wrapper" id="mainWrapper">
    <header class="main-header"><div class="header-left"><button id="headerMenuBtn" class="header-menu-btn" aria-label="Abrir menú">☰</button><h1 class="header-title">Ventas Diferidas</h1></div></header>
    <div class="main-content" id="acceso-ventas">
      <p id="estado-acceso" role="status" aria-live="polite">Verificando acceso…</p>
      <a href="/src/modulo/varios/login/index.php" id="ingresar-ventas" hidden>Iniciar sesión</a>
    </div>
    <main class="main-content vd" id="contenido-ventas" hidden>
      <section class="tabla-card" aria-labelledby="titulo-registro">
        <div class="tabla-header"><h2 id="titulo-registro" class="tabla-titulo">Registrar factura</h2></div>
        <div class="vd-cuerpo">
          <form id="buscar" class="vd-busqueda">
            <label>Folio <input class="filtro-select" name="folio" inputmode="numeric" pattern="[0-9]+" autocomplete="off" required></label>
            <button class="btn-buscar btn-buscar--ghost" type="submit">Buscar factura</button>
          </form>
          <form id="registrar" class="vd-registro" hidden>
            <label>Factura <select class="filtro-select" name="documento" aria-describedby="documento" required></select></label>
            <p id="documento" class="tabla-subtitulo"></p>
            <label>Motivo <textarea class="filtro-select" name="motivo" maxlength="1000" rows="3" required></textarea></label>
            <button class="btn-buscar" type="submit">Registrar pendiente</button>
          </form>
          <p id="estado" class="dashboard-status vd-mensaje" role="status" aria-live="polite"></p>
        </div>
      </section>
      <section class="tabla-card" aria-labelledby="titulo-listado">
        <div class="tabla-header"><h2 id="titulo-listado" class="tabla-titulo">Ventas registradas</h2>
          <div class="vd-filtros" role="group" aria-label="Estado de las ventas">
            <button class="btn-buscar btn-buscar--ghost" type="button" data-estado="PENDIENTE" aria-pressed="true">Pendientes</button>
            <button class="btn-buscar btn-buscar--ghost" type="button" data-estado="ACTIVADA" aria-pressed="false">Activadas</button>
            <button class="btn-buscar btn-buscar--ghost" type="button" data-estado="CANCELADA_NC" aria-pressed="false">Canceladas por NC</button>
          </div>
        </div>
        <p id="nota" class="dashboard-status vd-mensaje" hidden>El reconocimiento al vendedor no constituye facturación nueva del mes.</p>
        <p id="estado-listado" class="dashboard-status vd-mensaje" role="status" aria-live="polite"></p>
        <div class="tabla-wrapper" id="contenedor-ventas" role="region" tabindex="0" aria-labelledby="titulo-listado"><table class="dash-tabla">
          <thead><tr><th>Folio / fecha original</th><th>Cliente / RUT / CodAux</th><th>Vendedor / código</th><th>Monto</th><th>Estado / clasificación</th><th>Registro / motivo</th><th id="columna-final">Acción</th></tr></thead>
          <tbody id="ventas"></tbody>
        </table></div>
        <div class="tabla-footer vd-paginacion" role="group" aria-label="Paginación"><button class="btn-buscar btn-buscar--ghost" type="button" id="anterior" disabled>Anterior</button><span class="tabla-total" id="pagina"></span><button class="btn-buscar btn-buscar--ghost" type="button" id="siguiente" disabled>Siguiente</button></div>
      </section>
    </main>
  </div>
  <script src="ventas-diferidas.js?v=1.0.1" defer></script>
</body>
</html>
