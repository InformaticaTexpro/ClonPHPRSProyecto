const panel = document.querySelector('#admin-reapertura-devoluciones');
const form = panel.querySelector('form');
const abrir = panel.querySelector('[data-abrir-reapertura]');
const estado = panel.querySelector('[role=status]');

async function solicitar(ruta,datos) {
  const token = localStorage.getItem('token');
  const headers = { Accept:'application/json' };
  if (token) headers.Authorization = 'Bearer '+token;
  if (datos) headers['Content-Type'] = 'application/json';
  const r = await fetch('/api/devoluciones/'+ruta,{
    method:datos?'POST':'GET',headers,body:datos?JSON.stringify(datos):undefined,cache:'no-store',
  });
  const body = await r.json();
  if (!r.ok || !body.ok) throw new Error(body.mensaje || body.error || 'Permiso no disponible.');
  return body.datos;
}

async function usuarios() {
  const select=form.elements.usuario_id, valor=select.value;
  const lista=await solicitar('permiso-reapertura');
  select.replaceChildren(new Option('Seleccione un usuario',''),...lista.map(u=>new Option(
    u.nombre+(Number(u.permiso)?' · Puede reabrir':''),u.id)));
  select.value=valor;
}

abrir.addEventListener('click',async ()=>{
  abrir.disabled=true;
  estado.textContent='Cargando usuarios…';
  try { await usuarios();form.hidden=false;abrir.hidden=true;estado.textContent=''; }
  catch(e){estado.textContent=e.message;}
  finally{abrir.disabled=false;}
});

form.addEventListener('submit',async e=>{
  e.preventDefault();
  const boton=form.querySelector('button');
  boton.disabled=true;
  const body=Object.fromEntries(new FormData(form));
  try {
    await solicitar('permiso-reapertura',{...body,activo:body.activo==='1'});
    form.elements.motivo.value='';
    await usuarios();
    estado.textContent='Permiso actualizado.';
  } catch(error) {
    estado.textContent=error.message;
  } finally {
    boton.disabled=false;
  }
});

const tab=document.querySelector('[data-permission-anchor="specificAccessTitle"]');
document.querySelector('[data-tab="permisos"]').addEventListener('click',activar);
tab?.addEventListener('click',activar);
async function activar() {
  try {
    const contexto=await solicitar('contexto');
    panel.hidden=!contexto.roles.includes('administracion');
  } catch {
    panel.hidden=true;
  }
}
