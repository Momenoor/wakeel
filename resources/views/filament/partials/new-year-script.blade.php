{{--
    The New Year theme (App\Support\NewYearTheme): snow on one canvas and a string of lights along the top. Above the
    page and its menus, under its windows (Filament's modals are at 40), and it takes no clicks. Light on the computer:
    30 frames a second at most, few flakes, nothing at all while the tab is hidden. Never printed.
--}}
<style>
    .wk-ny-snow { position: fixed; inset: 0; z-index: 35; pointer-events: none; }
    .wk-ny-lights { position: fixed; inset: 0 0 auto; z-index: 35; display: flex; justify-content: space-around; pointer-events: none; border-top: 2px solid rgb(21 128 61); }
    .wk-ny-lights i { width: 7px; height: 10px; border-radius: 40% 40% 50% 50%; background: var(--wk-ny-color); box-shadow: 0 2px 7px var(--wk-ny-color); animation: wk-ny-twinkle 2.4s ease-in-out infinite; }
    .wk-ny-lights i:nth-child(4n+1) { --wk-ny-color: rgb(239 68 68); }
    .wk-ny-lights i:nth-child(4n+2) { --wk-ny-color: rgb(234 179 8); animation-delay: -.6s; }
    .wk-ny-lights i:nth-child(4n+3) { --wk-ny-color: rgb(34 197 94); animation-delay: -1.2s; }
    .wk-ny-lights i:nth-child(4n) { --wk-ny-color: rgb(59 130 246); animation-delay: -1.8s; }
    @keyframes wk-ny-twinkle { 50% { opacity: .35; } }
    .wk-ny-greeting { display: inline-flex; align-items: center; gap: .375rem; padding: .375rem .625rem; border-radius: 9999px; font-size: .8125rem; font-weight: 600; white-space: nowrap; color: rgb(3 105 161); background: rgb(14 165 233 / .12); cursor: pointer; }
    .wk-ny-greeting:hover { background: rgb(14 165 233 / .22); }
    .dark .wk-ny-greeting { color: rgb(186 230 253); }
    .wk-ny-greeting svg { width: 1.125rem; height: 1.125rem; flex-shrink: 0; }
    html:not(.wk-ny-on) .wk-ny-greeting svg { opacity: .4; }
    @media (max-width: 1023px) { .wk-ny-greeting { padding: .375rem; } .wk-ny-greeting span { display: none; } }
    @media print { .wk-ny-snow, .wk-ny-lights, .wk-ny-greeting { display: none !important; } }
</style>
<script>
    (() => {
        if (window.wkNewYear) {
            return;
        }
        window.wkNewYear = true;

        const endsAt = @js(\App\Support\NewYearTheme::endsAt()->getTimestampMs());
        const key = 'wakeel_new_year_snow';
        const root = document.documentElement;
        const frameEvery = 1000 / 30;

        let canvas = null;
        let lights = null;
        let context = null;
        let flakes = [];
        let frame = null;
        let last = 0;

        // As chosen in this browser; else on, unless the computer asks for less motion.
        const wanted = () => {
            let chosen = null;
            try {
                chosen = localStorage.getItem(key);
            } catch (e) {}

            return chosen === null ? ! matchMedia('(prefers-reduced-motion: reduce)').matches : chosen === '1';
        };

        // One in three is a six-armed flake, turning as it falls; the others are dots.
        const flake = (anywhere, star) => ({
            star,
            x: Math.random() * canvas.width,
            y: anywhere ? Math.random() * canvas.height : -10,
            size: star ? 5 + Math.random() * 4 : 1 + Math.random() * 2,
            speed: 22 + Math.random() * 38,
            sway: Math.random() * Math.PI * 2,
        });

        const fit = () => {
            if (! canvas) {
                return;
            }
            canvas.width = innerWidth;
            canvas.height = innerHeight;
            flakes = Array.from({ length: Math.min(80, Math.round(innerWidth / 18)) }, (_, index) => flake(true, index % 3 === 0));
            lights.replaceChildren(...Array.from({ length: Math.ceil(innerWidth / 56) }, () => document.createElement('i')));
        };

        const draw = (now) => {
            if (Date.now() >= endsAt) {
                stop();
                document.querySelectorAll('[data-wk-new-year]').forEach((button) => button.remove());
                return;
            }
            frame = requestAnimationFrame(draw);
            if (now - last < frameEvery - 2) {
                return;
            }
            const seconds = Math.min((now - last) / 1000, .1);
            last = now;

            context.clearRect(0, 0, canvas.width, canvas.height);
            // White does not show on a white page: a pale blue there.
            context.fillStyle = context.strokeStyle = root.classList.contains('dark') ? 'rgba(255, 255, 255, .75)' : 'rgba(110, 168, 224, .75)';
            context.lineWidth = 1.25;
            const dots = new Path2D();
            const stars = new Path2D();
            flakes.forEach((one, index) => {
                one.y += one.speed * seconds;
                one.sway += seconds;
                one.x += Math.sin(one.sway) * 12 * seconds;
                if (one.y > canvas.height + 10) {
                    one = flakes[index] = flake(false, one.star);
                }
                if (! one.star) {
                    dots.moveTo(one.x + one.size, one.y);
                    dots.arc(one.x, one.y, one.size, 0, Math.PI * 2);
                    return;
                }
                for (let arm = 0; arm < 6; arm++) {
                    const angle = one.sway / 3 + arm * Math.PI / 3;
                    const at = (length, turn = 0) => [one.x + Math.cos(angle + turn) * length, one.y + Math.sin(angle + turn) * length];
                    stars.moveTo(one.x, one.y);
                    stars.lineTo(...at(one.size));
                    stars.moveTo(...at(one.size * .9, .35));
                    stars.lineTo(...at(one.size * .55));
                    stars.lineTo(...at(one.size * .9, -.35));
                }
            });
            context.fill(dots);
            context.stroke(stars);
        };

        const run = () => {
            if (canvas && frame === null && ! document.hidden) {
                last = performance.now();
                frame = requestAnimationFrame(draw);
            }
        };

        const pause = () => {
            cancelAnimationFrame(frame);
            frame = null;
        };

        const start = () => {
            if (canvas || Date.now() >= endsAt) {
                return;
            }
            canvas = document.createElement('canvas');
            canvas.className = 'wk-ny-snow';
            lights = document.createElement('div');
            lights.className = 'wk-ny-lights';
            [canvas, lights].forEach((element) => element.setAttribute('aria-hidden', 'true'));
            context = canvas.getContext('2d');
            document.body.append(canvas, lights);
            root.classList.add('wk-ny-on');
            fit();
            run();
        };

        const stop = () => {
            pause();
            canvas?.remove();
            lights?.remove();
            canvas = lights = context = null;
            root.classList.remove('wk-ny-on');
        };

        document.addEventListener('visibilitychange', () => document.hidden ? pause() : run());
        addEventListener('resize', fit);
        document.addEventListener('click', (event) => {
            if (! event.target.closest?.('[data-wk-new-year]')) {
                return;
            }
            const on = canvas === null;
            try {
                localStorage.setItem(key, on ? '1' : '0');
            } catch (e) {}
            on ? start() : stop();
        });

        if (wanted()) {
            start();
        }
    })();
</script>
