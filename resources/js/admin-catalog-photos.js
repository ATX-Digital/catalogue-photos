(() => {
    const text = (element, content) => {
        if (element && element.textContent !== content) element.textContent = content;
    };

    const initSelection = (dashboard) => {
        const selectAll = dashboard.querySelector('[data-catalog-select-all]');
        if (selectAll) {
            const matching = dashboard.querySelector('[data-catalog-select-matching]');
            const selectionCount = dashboard.querySelector('[data-catalog-selection-count]');
            const numbers = new Intl.NumberFormat(document.documentElement.lang || undefined);
            const { _n, sprintf } = window.wp.i18n;
            const checkboxes = Array.from(dashboard.querySelectorAll('[data-catalog-select-item]'));
            const updatePageSelection = () => {
                const count = checkboxes.filter((item) => item.checked).length;
                selectAll.checked = count > 0 && count === checkboxes.length;
                selectAll.indeterminate = count > 0 && count < checkboxes.length;
                if (selectionCount) {
                    const total = matching.checked ? Number(selectionCount.dataset.catalogSelectionCount) : count;
                    /* translators: %s: number of selected products. */
                    text(selectionCount, sprintf(_n('%s product selected', '%s products selected', total, 'catalogue-photos'), numbers.format(total)));
                }
            };
            const checkPage = (checked) => {
                checkboxes.forEach((checkbox) => { checkbox.checked = checked; });
                updatePageSelection();
            };
            selectAll.addEventListener('change', () => {
                if (matching) matching.checked = false;
                checkPage(selectAll.checked);
            });
            matching?.addEventListener('change', () => checkPage(matching.checked));
            checkboxes.forEach((checkbox) => checkbox.addEventListener('change', () => {
                if (matching) matching.checked = false;
                updatePageSelection();
            }));
            if (matching?.checked) checkPage(true);
            else updatePageSelection();
        }
    };

    const pollProgress = (dashboard) => {
        const batches = Array.from(dashboard.querySelectorAll('[data-photo-batch]'));
        const reviewList = dashboard.querySelector('[data-batch-review]');
        let lastReviewMarkup = null;
        const job = dashboard.querySelector('[data-photo-job]');
        const active = (element) => element?.dataset.active === '1';
        const hasWork = () => active(job) || batches.some(active);
        if (!window.sidrocPhotoProgress || !hasWork()) return;

        const url = new URL(window.sidrocPhotoProgress.url, window.location.href);
        url.searchParams.set('action', 'sidroc_catalog_photo_progress');
        url.searchParams.set('_ajax_nonce', window.sidrocPhotoProgress.nonce);
        if (active(job)) {
            url.searchParams.set('job', job.dataset.photoJob);
            url.searchParams.set('product', job.dataset.product);
            url.searchParams.set('photo', job.dataset.photo);
            if (job.dataset.batchId) url.searchParams.set('batch', job.dataset.batchId);
        }
        if (batches.some(active)) url.searchParams.set('batches', '1');
        if (reviewList && batches.some(element => active(element) && element.dataset.photoBatch !== 'auto')) {
            url.searchParams.set('batch_page', reviewList.dataset.batchReview);
            if (reviewList.dataset.batchStatus) url.searchParams.set('batch_status', reviewList.dataset.batchStatus);
        }

        const render = (element, state) => {
            const progress = element.querySelector('progress');
            progress.max = state.max;
            progress.value = state.value;
            text(element.querySelector('[data-batch-mode]'), state.mode);
            text(element.querySelector('[data-batch-phase]'), state.phase_label);
            text(element.querySelector('[data-batch-label]'), state.progress_label);
            const reason = element.querySelector('[data-batch-reason]');
            const scope = element.querySelector('[data-batch-scope]');
            const processor = element.querySelector('[data-batch-processor]');
            const resume = element.querySelector('[data-batch-resume]');
            const stop = element.querySelector('[data-batch-stop]');
            const approve = element.querySelector('[data-batch-approve]');
            const failures = element.querySelector('[data-batch-failures]');
            text(reason, state.reason);
            text(scope, state.scope_label);
            text(processor, state.processor_label);
            reason.hidden = !state.reason;
            if (scope) scope.hidden = !state.scope_label;
            processor.hidden = !state.processor_label;
            if (resume) resume.hidden = state.phase !== 'paused';
            if (stop) stop.hidden = !['scanning', 'working', 'paused'].includes(state.phase);
            if (approve) approve.hidden = !state.review;
            if (failures) failures.hidden = !state.failed;
            element.dataset.active = state.active ? '1' : '0';
        };

        const renderDraft = (draft) => {
            const image = dashboard.querySelector('[data-photo-draft-image]');
            const fullSize = dashboard.querySelector('[data-photo-draft-file]');
            const product = dashboard.querySelector('[data-photo-draft-product]');
            const approve = dashboard.querySelector('[data-photo-draft-approve]');
            const generate = dashboard.querySelector('[data-photo-draft-generate]');
            const regenerate = dashboard.querySelector('[data-photo-draft-regenerate]');
            const reminder = dashboard.querySelector('[data-photo-draft-reminder]');
            text(dashboard.querySelector('[data-photo-draft-title]'), draft.title);
            image.src = draft.image;
            image.hidden = false;
            fullSize.href = draft.image;
            fullSize.hidden = false;
            dashboard.querySelector('[data-photo-draft-empty]').hidden = true;
            if (product && draft.product) {
                product.href = draft.product;
                product.hidden = false;
            }
            if (approve) approve.hidden = false;
            if (generate) generate.hidden = draft.generated;
            if (regenerate) regenerate.hidden = !draft.generated;
            if (reminder) reminder.hidden = !(draft.check_details ?? draft.generated);
        };

        const renderJob = (state) => {
            const bar = job.querySelector('progress');
            const cancel = dashboard.querySelector('[data-photo-job-cancel]');
            const actions = dashboard.querySelector('[data-photo-job-actions]');
            const refreshButton = dashboard.querySelector('[data-photo-job-refresh]');
            const review = job.querySelector('[data-photo-job-review]');
            bar.value = state.step;
            bar.hidden = state.step === 0;
            text(job.querySelector('[data-photo-job-status]'), state.label);
            text(job.querySelector('[data-photo-job-message]'), state.message);
            text(dashboard.querySelector('[data-photo-history-status]'), state.label);
            review.hidden = state.status !== 'review';
            if (cancel) cancel.hidden = state.status !== 'queued';
            if (actions) actions.hidden = state.active || Boolean(state.follow);
            if (refreshButton) refreshButton.hidden = !state.active;
            if (state.recommendation) {
                const recommendation = dashboard.querySelector('[data-photo-recommendation]');
                recommendation.dataset.recommendation = state.recommendation.code;
                text(recommendation.querySelector('strong'), state.recommendation.label);
                text(recommendation.querySelector('span'), state.recommendation.description);
            }
            if (state.draft) {
                renderDraft(state.draft);
                review.href = '#catalog-photo-review';
            }
            job.dataset.active = state.active || state.follow ? '1' : '0';
            if (state.follow && !pending) {
                load(new URL(state.follow), null, false);
            }
        };

        const refresh = async () => {
            if (!dashboard.isConnected) return;
            if (!document.hidden) {
                try {
                    const response = await fetch(url, { credentials: 'same-origin', cache: 'no-store' });
                    if (response.ok) {
                        const result = await response.json();
                        if (result.success && dashboard.isConnected) {
                            batches.forEach((element) => {
                                const state = result.data[element.dataset.photoBatch];
                                if (state) render(element, state);
                            });
                            if (job && result.data.job) renderJob(result.data.job);
                            const markup = result.data.batch_rows;
                            if (reviewList && typeof markup === 'string' && markup !== lastReviewMarkup) {
                                const focused = reviewList.contains(document.activeElement) ? document.activeElement : null;
                                const href = focused?.getAttribute('href');
                                reviewList.innerHTML = markup;
                                lastReviewMarkup = markup;
                                if (focused) {
                                    const link = Array.from(reviewList.querySelectorAll('a[href]')).find(item => item.getAttribute('href') === href);
                                    (link || reviewList.querySelector('[role="region"]'))?.focus({ preventScroll: true });
                                }
                            }
                        }
                    }
                } catch {
                    // A later poll can pick up progress after a temporary network error.
                }
            }
            if (dashboard.isConnected && hasWork()) window.setTimeout(refresh, 4000);
        };

        window.setTimeout(refresh, 4000);
    };

    const dashboardSelector = '.sidroc-catalog-photos';
    const adminPath = window.location.pathname;
    const postPath = new URL('admin-post.php', window.location.href).pathname;
    const isDashboard = (url) => url.origin === window.location.origin
        && url.pathname === adminPath && url.searchParams.get('page') === 'sidroc-catalog-photos';

    const initial = document.querySelector(dashboardSelector);
    if (!initial) return;
    const { __ } = window.wp.i18n;
    let pending;
    let posting = false;
    let renderedUrl = new URL(window.location.href);

    const initExclusions = (dashboard) => {
        const details = dashboard.querySelector('[data-catalog-exclusions]');
        if (!details) return;
        const output = details.querySelector('[data-catalog-exclusion-value]');
        const addToken = (label) => {
            const token = document.createElement('span');
            token.className = 'catalog-photo-exclusion-token';
            token.textContent = label;
            output.append(token);
        };
        details.addEventListener('change', () => {
            const selected = [...details.querySelectorAll('input:checked')];
            output.textContent = selected.length ? '' : __('None selected', 'catalogue-photos');
            selected.slice(0, 2).forEach((input) => addToken(input.nextElementSibling.textContent));
            if (selected.length > 2) {
                /* translators: %s: additional excluded recommendations. */
                addToken(window.wp.i18n.sprintf(__('+%s more', 'catalogue-photos'), (selected.length - 2).toLocaleString(document.documentElement.lang)));
            }
        });
        details.addEventListener('keydown', (event) => {
            if (event.key === 'Escape' && details.open) {
                details.open = false;
                details.querySelector('summary').focus();
            }
        });
    };

    const setup = (dashboard) => {
        initSelection(dashboard);
        initExclusions(dashboard);
        pollProgress(dashboard);
    };

    const load = async (url, body = null, push = true) => {
        if (posting) return;
        pending?.abort();
        const controller = new AbortController();
        pending = controller;
        posting = body !== null;
        const dashboard = document.querySelector(dashboardSelector);
        dashboard.setAttribute('aria-busy', 'true');
        dashboard.querySelector('[data-catalog-network-error]')?.remove();
        try {
            const response = await fetch(url, {
                method: body ? 'POST' : 'GET',
                body,
                credentials: 'same-origin',
                cache: 'no-store',
                signal: controller.signal,
            });
            if (controller.signal.aborted) return;

            const destination = body ? new URL(response.url) : url;
            if (response.redirected && !isDashboard(new URL(response.url))) {
                window.location.assign(response.url);
                return;
            }
            const page = new DOMParser().parseFromString(await response.text(), 'text/html');
            if (controller.signal.aborted) return;
            const fragment = page.querySelector(dashboardSelector);
            if (!response.ok || !fragment) throw new Error('Dashboard response unavailable.');

            if (push && destination.href !== window.location.href) {
                window.history.pushState(null, '', destination.href);
            }
            renderedUrl = destination;
            const next = document.importNode(fragment, true);
            dashboard.replaceWith(next);
            setup(next);
            const anchor = destination.hash && document.getElementById(destination.hash.slice(1));
            const focus = anchor || next.querySelector('.notice p') || next.querySelector('.catalog-photo-actions [aria-current="page"]')
                || next.querySelector('.nav-tab[aria-current="page"]');
            if (focus) {
                if (!focus.matches('a[href]')) focus.setAttribute('tabindex', '-1');
                focus.focus({ preventScroll: true });
                focus.scrollIntoView({ block: 'nearest' });
            }
        } catch {
            if (controller.signal.aborted) return;
            const notice = document.createElement('p');
            notice.className = 'notice notice-error catalog-photo-network-error';
            notice.dataset.catalogNetworkError = '';
            notice.setAttribute('role', 'alert');
            notice.textContent = body
                ? __('The update could not be confirmed. Check the current status before trying again.', 'catalogue-photos')
                : __('Could not load Catalogue Photos. Try again.', 'catalogue-photos');
            dashboard.prepend(notice);
        } finally {
            if (body) posting = false;
            if (pending === controller) {
                pending = undefined;
                dashboard.removeAttribute('aria-busy');
            }
        }
    };

    document.addEventListener('click', (event) => {
        const exclusions = document.querySelector('[data-catalog-exclusions][open]');
        if (exclusions && !exclusions.contains(event.target)) exclusions.open = false;

        if (event.defaultPrevented || event.button !== 0 || event.metaKey || event.ctrlKey || event.shiftKey || event.altKey) return;
        const link = event.target.closest(`${dashboardSelector} a[href]`);
        if (!link || (link.target && link.target !== '_self') || link.hasAttribute('download')) return;

        const url = new URL(link.href);
        if (!isDashboard(url)) return;
        if (url.hash && url.search === window.location.search) return;

        event.preventDefault();
        load(url);
    });

    document.addEventListener('submit', (event) => {
        const form = event.target;
        if (!form.closest(dashboardSelector) || event.defaultPrevented || form.target) return;
        const action = new URL(form.getAttribute('action') || window.location.href, window.location.href);
        if (action.origin !== window.location.origin) return;
        const fields = new FormData(form);
        const submitter = event.submitter;
        if (submitter?.name) fields.append(submitter.name, submitter.value);

        if (form.method === 'get' && action.pathname === adminPath && fields.get('page') === 'sidroc-catalog-photos') {
            event.preventDefault();
            action.search = new URLSearchParams(fields);
            load(action);
        } else if (form.method === 'post' && action.pathname === postPath && String(fields.get('action')).startsWith('sidroc_catalog_photo')) {
            event.preventDefault();
            load(action, fields);
        }
    });

    window.addEventListener('popstate', () => {
        const url = new URL(window.location.href);
        if (isDashboard(url) && url.search !== renderedUrl.search) load(url, null, false);
    });

    setup(initial);
})();
