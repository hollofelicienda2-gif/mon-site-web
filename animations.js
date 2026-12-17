/* Yodel - animations (accueil, à propos). Aucune bibliothèque requise. */
(function () {
    'use strict';
    var reduit = window.matchMedia && matchMedia('(prefers-reduced-motion: reduce)').matches;

    /* ---- Texte qui s'écrit puis s'efface, phrase après phrase ---- */
    function ecrire(el) {
        var phrases;
        try { phrases = JSON.parse(el.getAttribute('data-phrases')); } catch (e) { return; }
        if (!phrases || !phrases.length) return;
        var i = 0, j = 0, efface = false;
        (function tick() {
            var p = phrases[i];
            if (!efface) {
                j++; el.textContent = p.slice(0, j);
                if (j === p.length) { efface = true; return setTimeout(tick, 1700); }
                return setTimeout(tick, 70);
            }
            j--; el.textContent = p.slice(0, j);
            if (j === 0) { efface = false; i = (i + 1) % phrases.length; return setTimeout(tick, 350); }
            setTimeout(tick, 35);
        })();
    }

    function demarrer() {
        document.querySelectorAll('.typed[data-phrases]').forEach(ecrire);

        /* ---- Bandeau défilant : on duplique le contenu pour une boucle sans coupure ---- */
        document.querySelectorAll('.marquee-track').forEach(function (t) { t.innerHTML += t.innerHTML; });

        /* ---- Barre de progression + ombre de l'en-tête ---- */
        var barre = document.createElement('div');
        barre.className = 'scroll-progress';
        document.body.appendChild(barre);
        var header = document.querySelector('.site-header'), attente = false;
        function maj() {
            attente = false;
            var max = document.documentElement.scrollHeight - window.innerHeight;
            barre.style.transform = 'scaleX(' + (max > 0 ? Math.min(window.scrollY / max, 1) : 0) + ')';
            if (header) header.classList.toggle('scrolled', window.scrollY > 10);
        }
        window.addEventListener('scroll', function () { if (!attente) { attente = true; requestAnimationFrame(maj); } }, { passive: true });
        maj();

        /* ---- Apparition progressive des blocs (avec décalage entre frères) ---- */
        var cibles = document.querySelectorAll([
            '.hero-content > *', '.about-hero-content > *', '.section-header', '.section-title > *', '.card',
            '.about-text > *', '.vision-card', '.objectif-card', '.role-card',
            '.cta .container > *', '.about-cta .container > *', '.footer-grid > div',
            '.contact-hero > *', '.contact-info > *', '.contact-form'
        ].join(','));
        if (!('IntersectionObserver' in window)) return; // anciens navigateurs : tout reste visible
        var obs = new IntersectionObserver(function (entrees) {
            entrees.forEach(function (e) {
                if (e.isIntersecting) { e.target.classList.add('visible'); obs.unobserve(e.target); }
            });
        }, { threshold: 0.15, rootMargin: '0px 0px -40px 0px' });
        var rang = new Map();
        cibles.forEach(function (el) {
            var n = rang.get(el.parentNode) || 0;
            rang.set(el.parentNode, n + 1);
            el.style.setProperty('--d', Math.min(n * 0.13, 0.65) + 's');
            el.setAttribute('data-reveal', '');
            obs.observe(el);
        });
    }

    if (document.readyState === 'loading') document.addEventListener('DOMContentLoaded', demarrer);
    else demarrer();
})();
