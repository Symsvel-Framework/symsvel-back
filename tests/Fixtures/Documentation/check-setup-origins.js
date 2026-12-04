// Execute inside the actual rendered native form, using a real browser.
(() => {
    const field = name => document.getElementById(name);
    const assert = (condition, message) => {
        if (!condition) throw new Error(message);
    };
    const set = (name, value, event = 'input') => {
        field(name).value = value;
        field(name).dispatchEvent(new Event(event, { bubbles: true }));
    };
    const retry = document.querySelector('.form-errors') !== null;
    const scheme = field('origin_back').value.startsWith('https:') ? 'https' : 'http';
    const automatic = (scope, domain) => scheme + '://' + (scope === 'front' ? 'www' : scope) + '.' + domain;
    const check = (scope, expected) => assert(field('origin_' + scope).value === expected, 'Unexpected ' + scope + ': ' + field('origin_' + scope).value);
    try {
        if (retry) {
            check('back', automatic('back', 'old.example.test'));
            check('bo', automatic('bo', 'old.example.test'));
            check('app', '');
            check('front', scheme + '://custom.example.test/path');
            assert(field('origin_front').getAttribute('aria-invalid') === 'true', 'Missing error marker');
            assert(field('db_port').value === '3307', 'Custom port was lost');
        }
        set('local_domain', 'first.example.test');
        check('back', automatic('back', 'first.example.test'));
        check('bo', automatic('bo', 'first.example.test'));
        check('app', retry ? '' : automatic('app', 'first.example.test'));
        check('front', retry ? scheme + '://custom.example.test/path' : automatic('front', 'first.example.test'));
        set('origin_back', scheme + '://api.custom.test');
        set('local_domain', 'second.example.test', 'change');
        check('back', scheme + '://api.custom.test');
        check('bo', automatic('bo', 'second.example.test'));
        set('origin_back', automatic('back', 'second.example.test'));
        set('local_domain', 'third.example.test');
        check('back', automatic('back', 'third.example.test'));
        check('bo', automatic('bo', 'third.example.test'));
        check('app', retry ? '' : automatic('app', 'third.example.test'));
        check('front', retry ? scheme + '://custom.example.test/path' : automatic('front', 'third.example.test'));
        document.body.setAttribute('data-origin-test', 'passed');
    } catch (error) {
        document.body.setAttribute('data-origin-test', 'failed');
        document.body.setAttribute('data-origin-error', error.message);
    }
})();
