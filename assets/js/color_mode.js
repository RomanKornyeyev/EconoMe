/*!
 * Color mode toggler for Bootstrap's docs (https://getbootstrap.com/)
 * Copyright 2011-2024 The Bootstrap Authors
 * Licensed under the Creative Commons Attribution 3.0 Unported License.
 */

(() => {
  'use strict'

  const getStoredTheme = () => localStorage.getItem('theme')
  const setStoredTheme = theme => localStorage.setItem('theme', theme)

  const getPreferredTheme = () => {
    const storedTheme = getStoredTheme()
    if (storedTheme) {
      return storedTheme
    }

    return window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light'
  }

  // Color de la barra de estado del movil (PWA): el fondo de la pagina en cada
  // tema (--bs-body-bg de Bootstrap). La <meta> va antes que este script en el
  // <head>, asi que ya existe al ejecutarse.
  const themeColors = { light: '#ffffff', dark: '#212529' }

  const setTheme = theme => {
    const applied = theme === 'auto'
      ? (window.matchMedia('(prefers-color-scheme: dark)').matches ? 'dark' : 'light')
      : theme
    document.documentElement.setAttribute('data-bs-theme', applied)
    document.querySelector('meta[name="theme-color"]')
      ?.setAttribute('content', themeColors[applied] ?? themeColors.light)
  }

  setTheme(getPreferredTheme())

  // Hay botones de tema en el desplegable de la barra y en Mi cuenta >
  // Preferencias: se marcan todos los del tema activo, asi ambos selectores
  // van a la par.
  const showActiveTheme = (theme, focus = false) => {
    document.querySelectorAll('[data-bs-theme-value]').forEach(element => {
      const isActive = element.dataset.bsThemeValue === theme
      element.classList.toggle('active', isActive)
      element.setAttribute('aria-pressed', String(isActive))
    })

    const themeSwitcher = document.querySelector('#bd-theme')

    if (!themeSwitcher) {
      return
    }

    // El icono del boton de la barra sale de su propio desplegable
    const themeSwitcherText = document.querySelector('#bd-theme-text')
    const activeThemeIcon = document.querySelector('.theme-icon-active use')
    const btnToActive = document.querySelector(`#bd-theme + .dropdown-menu [data-bs-theme-value="${theme}"]`)
    if (!btnToActive) {
      return
    }
    const svgOfActiveBtn = btnToActive.querySelector('svg use').getAttribute('href')

    activeThemeIcon.setAttribute('href', svgOfActiveBtn)
    const themeSwitcherLabel = `${themeSwitcherText.textContent} (${btnToActive.dataset.bsThemeValue})`
    themeSwitcher.setAttribute('aria-label', themeSwitcherLabel)

    if (focus) {
      themeSwitcher.focus()
    }
  }

  window.matchMedia('(prefers-color-scheme: dark)').addEventListener('change', () => {
    const storedTheme = getStoredTheme()
    if (storedTheme !== 'light' && storedTheme !== 'dark') {
      setTheme(getPreferredTheme())
    }
  })

  window.addEventListener('DOMContentLoaded', () => {
    showActiveTheme(getPreferredTheme())

    document.querySelectorAll('[data-bs-theme-value]')
      .forEach(toggle => {
        toggle.addEventListener('click', () => {
          const theme = toggle.getAttribute('data-bs-theme-value')
          setStoredTheme(theme)
          setTheme(theme)
          // El foco vuelve al boton de la barra solo si se eligio en su
          // desplegable; desde Preferencias se queda donde esta.
          showActiveTheme(theme, toggle.closest('.dropdown-menu') !== null)
        })
      })
  })
})()
