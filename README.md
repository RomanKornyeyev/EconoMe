<p align="center">
    <img src="docs/images/dashboard-dark.png" alt="Dashboard de EconoMe: balance, flujo de caja del año y gastos por categoría" width="900">
</p>

# EconoMe

<p>
    <a href="https://github.com/RomanKornyeyev/EconoMe/tags"><img src="https://img.shields.io/github/v/tag/RomanKornyeyev/EconoMe?sort=semver&label=versi%C3%B3n&color=0d6efd" alt="Versión"></a>
    <a href="LICENSE.md"><img src="https://img.shields.io/badge/Licencia-PolyForm%20Noncommercial%201.0.0-lightgrey" alt="Licencia PolyForm Noncommercial 1.0.0"></a>
</p>

**EconoMe** es una aplicación web de finanzas personales, simple y visual. Registra tus ingresos y gastos en segundos, mira en gráficos en qué se te va el dinero, ponte presupuestos y deja que la nómina, el alquiler o las suscripciones se apunten solos. También puedes compartir cuentas con pareja, amigos o compañeros de piso, e instalarla en el móvil como una app más.

## Funciones

- 💸 **Movimientos:** registra ingresos y gastos en segundos, con tus propias categorías
- 📊 **Gráficos:** mira en qué se te va el dinero y cómo evoluciona mes a mes
- 🎯 **Presupuestos:** ponte límites y comprueba si los cumples
- 🔁 **Recurrentes:** nómina, alquiler y suscripciones se apuntan solos
- 👥 **Cuentas compartidas:** gestiona gastos comunes con pareja, amigos o compañeros de piso
- 📱 **En el móvil:** instálala como una app más (PWA)

## Stack tecnológico

- **Backend:** PHP 8.4+ y Symfony 8, con Doctrine ORM
- **Frontend:** plantillas Twig y JavaScript con Stimulus, sin Node (AssetMapper)
- **Estilos:** Bootstrap 5.3 y CSS propio
- **Gráficos:** Chart.js
- **Base de datos:** MySQL 8
- **Pruebas:** PHPUnit

## Arquitectura

Aplicación **monolítica** con patrón **MVC**: un único proyecto Symfony que genera el HTML en el servidor y usa JavaScript solo para la interacción.

- **Modelo:** entidades y consultas en [`src/Entity`](src/Entity) y [`src/Repository`](src/Repository)
- **Vista:** plantillas Twig en [`templates/`](templates)
- **Controlador:** [`src/Controller`](src/Controller), que recibe la petición y delega la lógica de negocio
- **Lógica de negocio:** aparte, en [`src/Service`](src/Service)


## Instalación local

Necesitas PHP 8.4+, MySQL 8, [Composer](https://getcomposer.org) y la [Symfony CLI](https://symfony.com/download).

```bash
# 1. Clonar
git clone https://github.com/RomanKornyeyev/EconoMe.git && cd EconoMe

# 2. Configurar: pon tus credenciales de MySQL en .env.local (el SMTP es opcional)
cp .env.local.example .env.local

# 3. Instalar dependencias y crear la base de datos
composer install
php bin/console doctrine:database:create --if-not-exists
php bin/console doctrine:migrations:migrate

# 4. Arrancar
symfony server:start
```

La app estará en `http://localhost:8000`. Al registrarte hay que confirmar el email: sin un servidor de correo configurado, el enlace se puede abrir desde el profiler de Symfony.

<details>
<summary>Extensiones de PHP en Debian/Ubuntu</summary>

```bash
sudo apt install php-mysql php-mbstring php-xml php-curl php-zip php-intl php-bcmath php-gd
```
</details>

## Despliegue

Guía para Apache en [DEPLOY.md](DEPLOY.md).

## Licencia

EconoMe es un proyecto de **código público** con licencia [PolyForm Noncommercial 1.0.0](LICENSE.md).

- ✅ Puedes ver el código, instalarlo, modificarlo y compartirlo para fines no comerciales.
- ❌ No puedes usarlo con fines comerciales: por ejemplo, venderlo, cobrar por ofrecerlo como servicio o usarlo en un negocio.
- Si compartes una copia, modificada o no, incluye la licencia y el aviso de copyright.
- 🤝 Los PRs son bienvenidos. Al enviar uno, aceptas las condiciones de [CONTRIBUTING.md](CONTRIBUTING.md): tu código sigue siendo tuyo, pero el autor de EconoMe puede usarlo también con fines comerciales.

Esto es un resumen; lo que vale es el texto de [LICENSE.md](LICENSE.md).

Las versiones hasta la v1.9.1 incluida se publicaron con licencia AGPL-3.0 y la conservan. Los componentes de terceros mantienen sus propias licencias.
