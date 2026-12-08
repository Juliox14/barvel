import test from 'node:test';
import assert from 'node:assert/strict';
import { gsap } from 'gsap';
import { createHeroEntranceTimeline } from '../resources/js/landing.js';
import { landingMotion } from '../resources/js/landing-config.js';

for (const viewport of ['desktop', 'mobile']) {
    test(`${viewport} hero entrance animates its transforms and reveals, then reverses cleanly`, () => {
        const settings = landingMotion[viewport];
        const chair = { scale: 1, xPercent: 0, yPercent: 0, transformOrigin: '', force3D: false };
        const background = { scale: 1, yPercent: 0 };
        const shade = { opacity: 0 };
        const header = { autoAlpha: 0, y: 0 };
        const reveals = [{ autoAlpha: 0, y: 0 }, { autoAlpha: 0, y: 0 }];
        const scrollIndicator = { autoAlpha: 0 };
        const timeline = createHeroEntranceTimeline(gsap, {
            chair,
            background,
            shade,
            header,
            reveals,
            scrollIndicator,
        }, settings);

        timeline.progress(0);

        assert.equal(chair.scale, settings.initialScale);
        assert.equal(chair.xPercent, settings.initialX);
        assert.equal(chair.yPercent, settings.initialY);
        assert.equal(chair.transformOrigin, landingMotion.chair.transformOrigin);
        assert.equal(background.scale, landingMotion.background.initialScale);
        assert.equal(background.yPercent, settings.backgroundInitialY);
        assert.equal(shade.opacity, landingMotion.shade.initialOpacity);
        assert.equal(header.autoAlpha, 0);
        assert.equal(reveals[0].autoAlpha, 0);
        assert.equal(reveals[1].autoAlpha, 0);
        assert.equal(scrollIndicator.autoAlpha, 0);

        timeline.time(1.3);
        assert.ok(chair.scale < settings.initialScale, 'the chair pulls back during the hero entrance');
        assert.ok(header.autoAlpha > 0, 'the header starts appearing before the hero entrance ends');
        assert.ok(reveals[0].autoAlpha > 0, 'hero copy starts appearing during the entrance');

        timeline.progress(1);
        assert.equal(chair.scale, 1);
        assert.equal(chair.xPercent, 0);
        assert.equal(chair.yPercent, 0);
        assert.equal(background.scale, 1);
        assert.equal(background.yPercent, 0);
        assert.equal(shade.opacity, 0);
        assert.equal(header.autoAlpha, 1);
        assert.equal(reveals[0].autoAlpha, 1);
        assert.equal(reveals[1].autoAlpha, 1);
        assert.equal(scrollIndicator.autoAlpha, 1);

        timeline.progress(0);
        assert.equal(chair.scale, settings.initialScale);
        assert.equal(chair.xPercent, settings.initialX);
        assert.equal(chair.yPercent, settings.initialY);
        assert.equal(background.scale, landingMotion.background.initialScale);
        assert.equal(background.yPercent, settings.backgroundInitialY);
        assert.equal(shade.opacity, landingMotion.shade.initialOpacity);
        assert.equal(header.autoAlpha, 0);
        assert.equal(reveals[0].autoAlpha, 0);
        assert.equal(reveals[1].autoAlpha, 0);
        assert.equal(scrollIndicator.autoAlpha, 0);

        timeline.kill();
    });
}

test('motion breakpoints depend on width, and pin distance is computed from viewport height', () => {
    assert.equal(landingMotion.breakpoints.desktop, '(min-width: 64rem)');
    assert.equal(landingMotion.breakpoints.mobile, '(max-width: 63.999rem)');
    assert.equal(landingMotion.desktop.scrollDistance(600), '+=900px');
    assert.equal(landingMotion.mobile.scrollDistance(600), '+=660px');
});
