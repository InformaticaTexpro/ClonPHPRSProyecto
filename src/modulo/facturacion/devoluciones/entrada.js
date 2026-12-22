const estadoEntrada = document.getElementById('estado-entrada');

function cargarScript(ruta) {
  return new Promise((resolver, rechazar) => {
    const script = document.createElement('script');
    script.src = new URL(ruta, import.meta.url);
    script.onload = resolver;
    script.onerror = rechazar;
    document.body.append(script);
  });
}

try {
  const respuesta = await fetch(new URL('index.html?v=20.0.0', import.meta.url));
  if (!respuesta.ok) throw new Error('Estructura de Devoluciones no disponible');
  const estructura = new DOMParser().parseFromString(await respuesta.text(), 'text/html');
  const partes = ['#sidebar', '.main-wrapper'].map(selector => estructura.querySelector(selector));
  if (partes.some(parte => !parte)) throw new Error('Estructura de Devoluciones incompleta');
  const nodos = partes.map(parte => document.importNode(parte, true));
  nodos[1].querySelector('#dev-dashboard')?.remove();
  for (const logo of nodos[0].querySelectorAll('img[src]')) logo.src = new URL(logo.getAttribute('src'), new URL('index.html', import.meta.url));
  const areas = { bodega: 'Bodega', laboratorio: 'Laboratorio', ventas: 'Ventas' };
  const titulo = nodos[1].querySelector('.header-title');
  if (titulo) titulo.textContent = areas[document.body.dataset.devolucionesContexto] || 'Devoluciones';
  estadoEntrada.before(...nodos);
  estadoEntrada.hidden = true;
  await cargarScript('../../../assets/js/app-sidebar.js?v=1.1.7');
  await cargarScript('../../../assets/js/inactividad.js?v=3.0.0');
  await import('./devoluciones-flujo.js?v=20.0.0');
} catch {
  estadoEntrada.hidden = false;
  estadoEntrada.textContent = 'No se pudo abrir Devoluciones. Recarga la página para reintentar.';
}
