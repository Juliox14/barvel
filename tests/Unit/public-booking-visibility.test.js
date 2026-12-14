import test from 'node:test';
import assert from 'node:assert/strict';
import { readFileSync } from 'node:fs';
import postcss from 'postcss';

const stylesheet = readFileSync(new URL('../../resources/css/public-booking.css', import.meta.url), 'utf8');
const css = postcss.parse(stylesheet);

function hasDisplayNone(selector, mediaQuery) {
    let found = false;

    css.walkAtRules('media', (media) => {
        if (media.params !== mediaQuery) {
            return;
        }

        media.walkRules((rule) => {
            if (rule.selectors.includes(selector) && rule.nodes.some((node) => node.prop === 'display' && node.value === 'none')) {
                found = true;
            }
        });
    });

    return found;
}

test('mobile wizard displays the panel matching each step and reserves summary for contact step', () => {
    for (const step of [1, 2, 3]) {
        assert.ok(
            hasDisplayNone(`[data-wizard-enhanced][data-wizard-step="${step}"] [data-step-panel]:not([data-step-panel="${step}"])`, '(max-width: 1023px)'),
            `step ${step} should hide every panel except its matching panel`,
        );
    }

    assert.ok(hasDisplayNone('[data-wizard-enhanced][data-wizard-step="4"] .bh-public-flow', '(max-width: 1023px)'));
    assert.ok(!hasDisplayNone('[data-wizard-enhanced][data-wizard-step="3"] .bh-public-flow', '(max-width: 1023px)'));
    assert.ok(hasDisplayNone('.bh-public-wizard:not([data-wizard-enhanced]) .bh-public-progress', '(max-width: 1023px)'));
    assert.ok(hasDisplayNone('.bh-public-mobile-bar', '(min-width: 1024px)'));
});
