/**
 * Site Agent Dashboard box. The server renders every state as HTML
 * (ajax_agent_widget); this file only loads it and sends button clicks.
 */
(function () {
    var cfg = window.rightbloggerAgentWidget;
    var box = document.querySelector('.rightblogger-agent-widget');
    if (!cfg || !box) {
        return;
    }

    function send(fields) {
        var body = new URLSearchParams({ action: 'rightblogger_agent_widget', nonce: cfg.nonce });
        Object.keys(fields).forEach(function (k) { body.append(k, fields[k]); });

        box.setAttribute('aria-busy', 'true');
        box.querySelectorAll('button, input').forEach(function (el) { el.disabled = true; });

        return fetch(cfg.ajaxUrl, { method: 'POST', credentials: 'same-origin', body: body })
            .then(function (res) { return res.json(); })
            .then(function (json) {
                if (!json || !json.success) {
                    throw new Error('failed');
                }
                box.innerHTML = json.data.html;
            })
            .catch(function () {
                box.querySelectorAll('button, input').forEach(function (el) {
                    el.disabled = false;
                    if (el.dataset.rbLabel) {
                        el.textContent = el.dataset.rbLabel;
                    }
                });
                window.alert(cfg.failed);
            })
            .then(function () { box.removeAttribute('aria-busy'); });
    }

    box.addEventListener('click', function (e) {
        var btn = e.target.closest('button[data-rb-op]');
        if (!btn) {
            return;
        }
        var op = btn.getAttribute('data-rb-op');
        if (op === 'approve' && !window.confirm(cfg.confirmApprove)) {
            return;
        }
        btn.dataset.rbLabel = btn.textContent;
        btn.textContent = cfg.working;
        send({ op: op, ids: btn.getAttribute('data-rb-ids') || '' });
    });

    box.addEventListener('submit', function (e) {
        var form = e.target.closest('form[data-rb-op="add_task"]');
        if (!form) {
            return;
        }
        e.preventDefault();
        var task = form.elements.task.value.trim();
        if (task) {
            send({ op: 'add_task', task: task });
        }
    });

    send({ op: 'load' });
})();
