/**
 * Live suggestions for the admin search box, plus the "/" shortcut that focuses it.
 *
 * Markup contract: a form[data-lp-admin-search] holding the input, an empty <ul> for
 * suggestions, and a JSON index in script[data-lp-admin-search-index]. Without this
 * script the form still submits to the results page.
 */
(function () {
    'use strict';

    var MAX_SUGGESTIONS = 8;

    function fold(text) {
        return String(text || '').trim().toLowerCase();
    }

    // Mirrors AdminSearchService::score() closely enough that the dropdown and the results page agree.
    function score(entry, words) {
        var label = fold(entry.label);
        var context = fold(entry.parent + ' ' + entry.group);
        var keywords = fold(entry.keywords);
        var total = 0;

        for (var i = 0; i < words.length; i++) {
            var word = words[i];
            var wordScore = 0;

            if (label === word) {
                wordScore = 100;
            } else if (label.indexOf(word) === 0) {
                wordScore = 80;
            } else if ((' ' + label).indexOf(' ' + word) !== -1) {
                wordScore = 60;
            } else if (label.indexOf(word) !== -1) {
                wordScore = 40;
            } else if ((' ' + context).indexOf(' ' + word) !== -1) {
                wordScore = 20;
            } else if ((' ' + keywords).indexOf(' ' + word) !== -1) {
                wordScore = 10;
            } else if ((context + ' ' + keywords).indexOf(word) !== -1) {
                wordScore = 5;
            }

            if (wordScore === 0) {
                return 0;
            }

            total += wordScore;
        }

        return total;
    }

    function init(form) {
        var input = form.querySelector('[data-lp-admin-search-input]');
        var list = form.querySelector('.lp-admin__search-suggestions');
        var indexNode = form.querySelector('[data-lp-admin-search-index]');

        if (!input || !list || !indexNode) {
            return;
        }

        var entries;

        try {
            entries = JSON.parse(indexNode.textContent || '[]');
        } catch (error) {
            return;
        }

        var active = -1;
        var options = [];

        function close() {
            list.hidden = true;
            list.textContent = '';
            options = [];
            active = -1;
            input.setAttribute('aria-expanded', 'false');
            input.removeAttribute('aria-activedescendant');
        }

        function setActive(position) {
            if (options.length === 0) {
                return;
            }

            active = (position + options.length) % options.length;

            options.forEach(function (option, optionPosition) {
                var selected = optionPosition === active;
                option.classList.toggle('is-active', selected);
                option.setAttribute('aria-selected', selected ? 'true' : 'false');
            });

            input.setAttribute('aria-activedescendant', options[active].id);
        }

        function render() {
            var words = fold(input.value).split(/\s+/).filter(Boolean);

            if (words.length === 0) {
                close();
                return;
            }

            var matches = [];

            entries.forEach(function (entry, position) {
                var entryScore = score(entry, words);

                if (entryScore > 0) {
                    matches.push({ entry: entry, score: entryScore, position: position });
                }
            });

            matches.sort(function (a, b) {
                return b.score - a.score || a.position - b.position;
            });

            list.textContent = '';
            options = [];
            active = -1;

            matches.slice(0, MAX_SUGGESTIONS).forEach(function (match, position) {
                var item = document.createElement('li');
                var link = document.createElement('a');
                var context = document.createElement('span');

                item.id = 'lp-admin-search-option-' + position;
                item.setAttribute('role', 'option');
                item.setAttribute('aria-selected', 'false');
                item.className = 'lp-admin__search-suggestion';
                link.href = match.entry.url;
                link.tabIndex = -1;
                link.textContent = match.entry.label;
                context.className = 'lp-admin__search-result-context';
                context.textContent = match.entry.parent;
                item.appendChild(link);
                item.appendChild(context);
                list.appendChild(item);
                options.push(item);
            });

            list.hidden = options.length === 0;
            input.setAttribute('aria-expanded', options.length === 0 ? 'false' : 'true');
        }

        input.addEventListener('input', render);

        input.addEventListener('keydown', function (event) {
            if (event.key === 'ArrowDown') {
                event.preventDefault();
                setActive(active + 1);
            } else if (event.key === 'ArrowUp') {
                event.preventDefault();
                setActive(active - 1);
            } else if (event.key === 'Enter' && active >= 0) {
                // Without a highlighted suggestion Enter falls through to the form's own GET submit.
                event.preventDefault();
                window.location.href = options[active].querySelector('a').href;
            } else if (event.key === 'Escape') {
                close();
            }
        });

        // mousedown fires before the input blurs, so the click still lands on the suggestion.
        list.addEventListener('mousedown', function (event) {
            var link = event.target.closest ? event.target.closest('a') : null;

            if (link) {
                event.preventDefault();
                window.location.href = link.href;
            }
        });

        document.addEventListener('click', function (event) {
            if (!form.contains(event.target)) {
                close();
            }
        });

        input.addEventListener('focus', function () {
            if (input.value !== '') {
                render();
            }
        });
    }

    document.addEventListener('DOMContentLoaded', function () {
        var forms = document.querySelectorAll('form[data-lp-admin-search]');

        forms.forEach(init);

        document.addEventListener('keydown', function (event) {
            var target = event.target;
            var typing = target && (target.isContentEditable || /^(INPUT|TEXTAREA|SELECT)$/.test(target.tagName));

            if (event.key !== '/' || typing || event.ctrlKey || event.metaKey || event.altKey || forms.length === 0) {
                return;
            }

            var input = forms[0].querySelector('[data-lp-admin-search-input]');

            if (input) {
                event.preventDefault();
                input.focus();
                input.select();
            }
        });
    });
}());
