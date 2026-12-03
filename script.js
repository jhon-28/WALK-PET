// Walk-Pet: los datos se guardan en MySQL a través de la API PHP (carpeta api/).
// Utilidad para buscar elementos HTML por su identificador.
const $ = id => document.getElementById(id);
// Convierte caracteres especiales en entidades HTML para mostrar texto de forma segura.
const esc = t => String(t ?? '').replace(/[&<>"']/g, c => ({ '&': '&amp;', '<': '&lt;', '>': '&gt;', '"': '&quot;', "'": '&#39;' }[c]));
// Lee el valor de un campo y elimina espacios sobrantes al inicio y al final.
const val = id => $(id).value.trim();
// Devuelve el nombre visible correspondiente al rol.
const rolTxt = r => r === 'dueno' ? 'Dueño de mascota' : 'Paseador';
// Muestra un mensaje y aplica o quita el estilo de error.
const aviso = (id, texto, error) => { const e = $(id); e.textContent = texto; e.classList.toggle('error', !!error); e.classList.remove('oculto'); };
// Usuario con sesión iniciada (lo devuelve el servidor).
let yo = null;
// Llama a la API: con datos hace POST (JSON); sin datos hace GET. Lanza Error con el mensaje del servidor.
async function api(ruta, datos) {
    const opciones = datos === undefined ? {} : { method: 'POST', headers: { 'Content-Type': 'application/json' }, body: JSON.stringify(datos) };
    const r = await fetch('api.php?accion=' + ruta, opciones);
    const j = await r.json().catch(() => ({}));
    if (!r.ok) throw new Error(j.error || 'Error del servidor.');
    return j;
}

/* ---------- Ventana de acceso ---------- */
// Abre la ventana indicada y muestra inicialmente el inicio de sesión.
function mostrar(id) { $(id).classList.remove('oculto'); cambiarTab('login'); }
// Oculta la ventana de inicio de sesión y registro.
function cerrarAuth() { $('s-login').classList.add('oculto'); }

// Cambia entre las pestañas de acceso y registro, y actualiza sus mensajes y campos.
function cambiarTab(tipo) {
    const login = tipo === 'login';
    $('form-login').classList.toggle('oculto', !login);
    $('form-registro').classList.toggle('oculto', login);
    $('tab-login').classList.toggle('activo', login);
    $('tab-registro').classList.toggle('activo', !login);
    $('msg-auth').classList.add('oculto');
    if (!login) cambiarRol();
}

// Muestra los campos del rol elegido y desactiva los demás para que no bloqueen el envío.
function cambiarRol() {
    const dueno = document.querySelector('input[name="rol"]:checked').value === 'dueno';
    [['campos-dueno', dueno], ['campos-paseador', !dueno]].forEach(([id, on]) => {
        $(id).classList.toggle('oculto', !on);
        $(id).querySelectorAll('input,select,textarea').forEach(e => e.disabled = !on);
    });
}

// Detiene el envío HTML habitual y ejecuta el registro o el inicio de sesión.
function procesarFormulario(event, accion) {
    event.preventDefault();
    accion === 'Registro' ? registrar() : iniciarSesion();
}

// Comprueba los datos y crea una cuenta de dueño o paseador en la base de datos.
async function registrar() {
    const rol = document.querySelector('input[name="rol"]:checked').value;
    const correo = val('reg-email').toLowerCase();
    if ($('reg-password').value !== $('reg-confirm').value) return aviso('msg-auth', 'Las contraseñas no coinciden. Verifica e intenta de nuevo.', true);

    const u = { nombre: val('reg-name'), telefono: val('reg-phone'), correo, password: $('reg-password').value, rol };
    if (rol === 'dueno') u.mascota = { nombre: val('pet-name'), tipo: val('pet-type'), edad: val('pet-age'), tamano: val('pet-size'), notas: val('pet-notes') };
    else Object.assign(u, { experiencia: val('wk-exp'), tarifa: Number(val('wk-rate')), descripcion: val('wk-desc') });

    try { await api('registro', u); } catch (e) { return aviso('msg-auth', e.message, true); }

    document.querySelector('#form-registro form').reset();
    cambiarTab('login');
    $('login-email').value = correo;
    $('login-password').focus();
    aviso('msg-auth', 'Cuenta creada. Inicia sesión para continuar.');
}

// Valida las credenciales en el servidor; si son correctas, abre la aplicación.
async function iniciarSesion() {
    try {
        yo = (await api('login', { correo: val('login-email').toLowerCase(), password: $('login-password').value })).usuario;
    } catch (e) { return aviso('msg-auth', e.message, true); }
    document.querySelector('#form-login form').reset();
    cerrarAuth();
    abrirApp();
}

// Finaliza la sesión y vuelve a la pantalla de inicio.
async function cerrarSesion() {
    await api('logout', {}).catch(() => {});
    yo = null;
    cerrarPerfil();
    $('app').classList.add('oculto');
    $('landing').classList.remove('oculto');
    scrollTo(0, 0);
}

/* ---------- App ---------- */
// Muestra la app y ajusta títulos y lista de acuerdo con el rol del usuario.
function abrirApp() {
    const dueno = yo.rol === 'dueno';
    $('landing').classList.add('oculto');
    $('app').classList.remove('oculto');
    pintarCabecera();
    $('titulo-lista').textContent = dueno ? 'Paseadores disponibles' : 'Mascotas que necesitan paseo';
    $('sub-lista').textContent = dueno ? 'Elige un paseador y envíale tu solicitud.' : 'Acepta los paseos que se ajusten a tu agenda.';
    pintarLista();
}

// Actualiza el nombre, el rol y la inicial del avatar de la cabecera.
function pintarCabecera() {
    $('app-nombre').textContent = yo.nombre;
    $('app-rol').textContent = rolTxt(yo.rol);
    $('app-avatar').textContent = yo.nombre[0].toUpperCase();
}

// El dueño ve paseadores y el paseador ve mascotas; las trae de la base de datos.
async function pintarLista() {
    const dueno = yo.rol === 'dueno';
    const [boton, listo] = dueno ? ['Solicitar paseo', 'Solicitud enviada'] : ['Aceptar paseo', 'Paseo aceptado'];
    let items = [];
    try { items = (await api('lista')).items; } catch (e) { $('lista').innerHTML = `<p>${esc(e.message)}</p>`; return; }
    $('lista').innerHTML = items.map(x => {
        const lineas = dueno ? ['Experiencia: ' + x.experiencia, x.descripcion] : [`${x.tipo} · ${x.edad} años · ${x.tamano}`, x.notas, 'Dueño: ' + x.dueno];
        const hecho = Number(x.solicitado) === 1;
        return `<article class="tarjeta">
            <h3>${esc(x.nombre)}</h3>
            ${lineas.filter(Boolean).map(l => `<p>${esc(l)}</p>`).join('')}
            ${dueno ? `<p class="dato">$${Number(x.tarifa).toLocaleString('es-CO')} por paseo</p>` : ''}
            <button type="button" data-id="${esc(x.id)}" ${hecho ? 'disabled' : ''}>${hecho ? listo : boton}</button>
        </article>`;
    }).join('') || `<p>Aún no hay ${dueno ? 'paseadores' : 'mascotas'} registrados.</p>`;
}

$('lista').onclick = async e => {
    // Ignora clics fuera de los botones de solicitud o aceptación.
    const b = e.target.closest('button[data-id]');
    if (!b) return;
    // Guarda la solicitud en la base de datos y redibuja la lista.
    try { await api('solicitar', { destinatario_id: Number(b.dataset.id) }); } catch (err) { alert(err.message); }
    pintarLista();
};

/* ---------- Perfil ---------- */
// Rellena los campos con los datos actuales y muestra la ventana del perfil.
function abrirPerfil() {
    $('perfil-nombre').value = yo.nombre;
    $('perfil-telefono').value = yo.telefono;
    $('perfil-correo').value = yo.correo;
    $('perfil-rol').textContent = rolTxt(yo.rol);
    $('msg-perfil').classList.add('oculto');
    $('s-perfil').classList.remove('oculto');
}
// Cierra la ventana del perfil.
function cerrarPerfil() { $('s-perfil').classList.add('oculto'); }

// Guarda el nombre y teléfono editados en la base de datos y refresca la cabecera.
async function guardarPerfil(event) {
    event.preventDefault();
    try {
        yo = (await api('perfil', { nombre: val('perfil-nombre'), telefono: val('perfil-telefono') })).usuario;
    } catch (e) { return aviso('msg-perfil', e.message, true); }
    pintarCabecera();
    aviso('msg-perfil', 'Cambios guardados.');
}

// Ajusta los campos visibles del registro según el rol seleccionado inicialmente.
cambiarRol();
// Si ya hay una sesión abierta en el servidor, entra directo a la app.
api('sesion').then(r => { yo = r.usuario; abrirApp(); }).catch(() => {});