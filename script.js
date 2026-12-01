// Muestra el contenedor principal cuando se oprime el botón de la barra
function mostrar(idSeccion) {
    const seccion = document.getElementById(idSeccion);
    if (seccion) {
        seccion.classList.remove('oculto');
        cambiarTab('login'); // Abre por defecto en "Iniciar sesión"
    }
}

// Oculta todo el módulo de autenticación
function cerrarAuth() {
    document.getElementById('s-login').classList.add('oculto');
}

// Alterna entre el formulario de Iniciar sesión y el de Registrarme
function cambiarTab(tipo) {
    const formLogin = document.getElementById('form-login');
    const formRegistro = document.getElementById('form-registro');
    const tabLogin = document.getElementById('tab-login');
    const tabRegistro = document.getElementById('tab-registro');

    if (tipo === 'login') {
        formLogin.classList.remove('oculto');
        formRegistro.classList.add('oculto');
        tabLogin.classList.add('activo');
        tabRegistro.classList.remove('activo');
    } else {
        formLogin.classList.add('oculto');
        formRegistro.classList.remove('oculto');
        tabLogin.classList.remove('activo');
        tabRegistro.classList.add('activo');
    }
}

// Validación básica al enviar cualquiera de los formularios
function procesarFormulario(event, accion) {
    event.preventDefault();

    if (accion === 'Registro') {
        const pass = document.getElementById('reg-password').value;
        const confirm = document.getElementById('reg-confirm').value;

        if (pass !== confirm) {
            alert('Las contraseñas no coinciden. Verifica e intenta de nuevo.');
            return;
        }
    }

    alert(accion + ' exitoso en Walk-Pet.');
    cerrarAuth();
}