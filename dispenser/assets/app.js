document.addEventListener('DOMContentLoaded', function() {
    const appContent = document.getElementById('appContent');
    const videoModal = document.getElementById('videoModal');
    const videoModalFrame = document.getElementById('videoModalFrame');
    const videoModalLink = document.getElementById('videoModalLink');
    const videoModalMinimize = document.getElementById('videoModalMinimize');
    const videoNowPlayingTitle = document.getElementById('videoNowPlayingTitle');
    let debounceTimer = null;
    let currentController = null;
    let lastFocusedElement = null;
    let activePlayingLinkId = null;
    const listStateStorageKey = 'polarityDispenser.listState';

    if (!appContent) return;

    function usePreviewFallback(image) {
        if (!image.dataset.previewFallback || !image.complete || image.naturalWidth > 120) return;
        const fallback = image.dataset.previewFallback;
        delete image.dataset.previewFallback;
        image.src = fallback;
    }

    function handlePreviewLoad(event) {
        if (event.target instanceof HTMLImageElement) usePreviewFallback(event.target);
    }

    appContent.addEventListener('load', handlePreviewLoad, true);
    appContent.addEventListener('error', handlePreviewLoad, true);
    appContent.querySelectorAll('img[data-preview-fallback]').forEach(usePreviewFallback);

    if ('scrollRestoration' in window.history) {
        window.history.scrollRestoration = 'manual';
    }

    function searchInput() {
        return document.getElementById('searchInput');
    }

    function clearButton() {
        return document.getElementById('clearSearch');
    }

    function setLoading(isLoading) {
        appContent.classList.toggle('is-loading', isLoading);
        const input = searchInput();
        if (input) input.setAttribute('aria-busy', isLoading ? 'true' : 'false');
    }

    function markPlayingItem() {
        appContent.querySelectorAll('.link-item.is-playing, .link-detail-item.is-playing').forEach(item => {
            item.classList.remove('is-playing');
        });

        if (!activePlayingLinkId) return;

        appContent.querySelectorAll('.link-item[data-link-id], .link-detail-item[data-link-id]').forEach(item => {
            if (item.dataset.linkId === activePlayingLinkId) {
                item.classList.add('is-playing');
            }
        });
    }

    function withPartial(url, partial) {
        const nextUrl = new URL(url, window.location.href);
        if (partial) {
            nextUrl.searchParams.set('partial', partial);
        } else {
            nextUrl.searchParams.delete('partial');
        }
        return nextUrl;
    }

    function normalizeListState(state) {
        if (!state || typeof state.url !== 'string') return null;

        try {
            const url = withPartial(state.url, null);
            if (url.origin !== window.location.origin) return null;

            return {
                url: url.href,
                scrollY: Math.max(0, parseInt(state.scrollY, 10) || 0)
            };
        } catch (error) {
            return null;
        }
    }

    function readStoredListState() {
        try {
            return normalizeListState(JSON.parse(window.sessionStorage.getItem(listStateStorageKey) || 'null'));
        } catch (error) {
            return null;
        }
    }

    function currentListState() {
        return normalizeListState(window.history.state && window.history.state.linksListState) || readStoredListState();
    }

    function saveListState(url, scrollY) {
        const state = normalizeListState({
            url: url,
            scrollY: scrollY
        });
        if (!state) return null;

        try {
            window.sessionStorage.setItem(listStateStorageKey, JSON.stringify(state));
        } catch (error) {
            // Session storage is a convenience for reloads; history state still covers AJAX navigation.
        }

        const nextHistoryState = Object.assign({}, window.history.state || {}, {
            linksListState: state
        });
        window.history.replaceState(nextHistoryState, '', window.location.href);

        return state;
    }

    function updateListLinks() {
        const state = currentListState();
        const fallbackUrl = new URL(document.body.dataset.home || './index.php', document.baseURI).href;
        appContent.querySelectorAll('[data-list-link]').forEach(link => {
            link.href = state ? state.url : fallbackUrl;
        });
    }

    function restoreScrollPosition(scrollY) {
        if (typeof scrollY !== 'number') return;

        window.requestAnimationFrame(() => {
            window.scrollTo({ left: 0, top: scrollY, behavior: 'auto' });
            window.setTimeout(() => {
                window.scrollTo({ left: 0, top: scrollY, behavior: 'auto' });
            }, 100);
        });
    }

    function captureFocusedSearch() {
        const input = searchInput();
        if (!input || document.activeElement !== input) return null;

        return {
            value: input.value,
            selectionStart: input.selectionStart,
            selectionEnd: input.selectionEnd,
            selectionDirection: input.selectionDirection
        };
    }

    function restoreFocusedSearch(state) {
        if (!state) return;

        const input = searchInput();
        if (!input) return;

        try {
            input.focus({ preventScroll: true });
        } catch (error) {
            input.focus();
        }

        if (typeof input.setSelectionRange === 'function') {
            const length = input.value.length;
            const start = Math.min(state.selectionStart ?? length, length);
            const end = Math.min(state.selectionEnd ?? start, length);

            try {
                input.setSelectionRange(start, end, state.selectionDirection || 'none');
            } catch (error) {
                // Some browsers expose selection APIs inconsistently for search inputs.
            }
        }
    }

    function listUrl(page, partial) {
        const url = new URL(document.body.dataset.home || './index.php', document.baseURI);
        const input = searchInput();
        const category = document.querySelector('#linksSearchForm [name="category"]')?.value;
        if (category) url.searchParams.set('category', category);
        const searchTerm = input ? input.value.trim() : '';
        if (searchTerm) {
            url.searchParams.set('q', searchTerm);
        }
        if (page > 1) {
            url.searchParams.set('page', page);
        }
        if (partial) {
            url.searchParams.set('partial', 'links');
        }
        return url;
    }

    function loadUrl(url, partial, pushHistory, options) {
        options = options || {};
        if (currentController) {
            currentController.abort();
        }
        currentController = new AbortController();
        setLoading(true);

        const partialUrl = withPartial(url, partial);
        const historyUrl = withPartial(url, null);

        fetch(partialUrl, {
            headers: { 'X-Requested-With': 'XMLHttpRequest' },
            signal: currentController.signal
        })
            .then(response => response.ok ? response.json() : Promise.reject(new Error('Request failed')))
            .then(data => {
                const focusedSearch = captureFocusedSearch();
                appContent.innerHTML = data.html;
                const input = searchInput();
                const button = clearButton();
                if (input) {
                    if (focusedSearch) {
                        input.value = focusedSearch.value;
                    } else if (typeof data.search === 'string') {
                        input.value = data.search;
                    }
                }
                if (button && input) {
                    button.style.display = input.value.trim() ? 'inline-block' : 'none';
                }
                updateListLinks();
                restoreFocusedSearch(focusedSearch);
                markPlayingItem();
                const historyState = options.historyState || {};
                if (partial === 'detail') {
                    const listState = currentListState();
                    if (listState) {
                        historyState.linksListState = listState;
                    }
                }
                if (pushHistory) {
                    window.history.pushState(historyState, '', historyUrl);
                } else {
                    window.history.replaceState(historyState, '', historyUrl);
                }
                if (typeof options.restoreScrollY === 'number') {
                    restoreScrollPosition(options.restoreScrollY);
                } else if (options.scrollToTop) {
                    restoreScrollPosition(0);
                }
            })
            .catch(error => {
                if (error.name !== 'AbortError') {
                    window.location.href = historyUrl;
                }
            })
            .finally(() => {
                setLoading(false);
            });
    }

    function loadList(page, pushHistory) {
        loadUrl(listUrl(page, true), 'links', pushHistory);
    }

    function queueSearch() {
        window.clearTimeout(debounceTimer);
        debounceTimer = window.setTimeout(() => loadList(1, false), 250);
    }

    function openVideoModal(videoId, youtubeUrl, title, linkId) {
        if (!videoModal || !videoModalFrame || !videoModalLink) return;

        lastFocusedElement = document.activeElement;
        activePlayingLinkId = linkId || null;
        videoModalFrame.innerHTML = '';
        videoModal.classList.remove('is-minimized');

        const iframe = document.createElement('iframe');
        iframe.src = 'https://www.youtube-nocookie.com/embed/' + encodeURIComponent(videoId) + '?autoplay=1&rel=0';
        iframe.title = 'YouTube video player';
        iframe.allow = 'accelerometer; autoplay; clipboard-write; encrypted-media; gyroscope; picture-in-picture; web-share';
        iframe.allowFullscreen = true;
        iframe.loading = 'lazy';
        iframe.className = 'link-video';

        videoModalFrame.appendChild(iframe);
        videoModalLink.href = youtubeUrl || 'https://www.youtube.com/watch?v=' + encodeURIComponent(videoId);
        if (videoNowPlayingTitle) {
            videoNowPlayingTitle.textContent = title || 'YouTube video';
        }
        if (videoModalMinimize) {
            videoModalMinimize.textContent = 'Minimize';
            videoModalMinimize.setAttribute('aria-label', 'Minimize video');
        }
        videoModal.hidden = false;
        document.body.classList.add('modal-open');
        markPlayingItem();

        if (videoModalMinimize) videoModalMinimize.focus();
    }

    function closeVideoModal() {
        if (!videoModal || !videoModalFrame) return;

        videoModal.hidden = true;
        videoModal.classList.remove('is-minimized');
        videoModalFrame.innerHTML = '';
        activePlayingLinkId = null;
        markPlayingItem();
        document.body.classList.remove('modal-open');

        if (lastFocusedElement && typeof lastFocusedElement.focus === 'function') {
            lastFocusedElement.focus();
        }
    }

    function minimizeVideoModal() {
        if (!videoModal || !videoModalMinimize) return;

        videoModal.classList.add('is-minimized');
        document.body.classList.remove('modal-open');
        videoModalMinimize.textContent = 'Make big again';
        videoModalMinimize.setAttribute('aria-label', 'Make video big again');
        videoModalMinimize.focus();
    }

    function restoreVideoModal() {
        if (!videoModal || !videoModalMinimize) return;

        videoModal.classList.remove('is-minimized');
        document.body.classList.add('modal-open');
        videoModalMinimize.textContent = 'Minimize';
        videoModalMinimize.setAttribute('aria-label', 'Minimize video');
        videoModalMinimize.focus();
    }

    function toggleVideoSize() {
        if (!videoModal || videoModal.hidden) return;
        if (videoModal.classList.contains('is-minimized')) {
            restoreVideoModal();
        } else {
            minimizeVideoModal();
        }
    }

    document.addEventListener('input', function(e) {
        if (e.target && e.target.id === 'searchInput') {
            queueSearch();
        }
    });

    document.addEventListener('keydown', function(e) {
        if (e.target && e.target.id === 'searchInput' && e.key === 'Escape') {
            e.target.value = '';
            loadList(1, false);
            return;
        }

        if (e.key === 'Escape' && videoModal && !videoModal.hidden && !videoModal.classList.contains('is-minimized')) {
            closeVideoModal();
        }
    });

    document.addEventListener('click', function(e) {
        const clear = e.target.closest('#clearSearch');
        if (clear) {
            e.preventDefault();
            const input = searchInput();
            if (input) {
                input.value = '';
                loadList(1, false);
                input.focus();
            }
            return;
        }

        const pageLink = e.target.closest('.pagination-link[href], [data-filter]');
        if (pageLink && appContent.contains(pageLink)) {
            window.clearTimeout(debounceTimer);
            e.preventDefault();
            loadUrl(pageLink.href, 'links', true);
            return;
        }

        const detailLink = e.target.closest('[data-detail-link]');
        if (detailLink && appContent.contains(detailLink)) {
            e.preventDefault();
            saveListState(window.location.href, window.scrollY);
            loadUrl(detailLink.href, 'detail', true, {
                scrollToTop: true
            });
            return;
        }

        const listLink = e.target.closest('[data-list-link]');
        if (listLink && appContent.contains(listLink)) {
            e.preventDefault();
            const state = currentListState();
            loadUrl(state ? state.url : listLink.href, 'links', true, {
                historyState: state ? { linksListState: state } : {},
                restoreScrollY: state ? state.scrollY : undefined
            });
            return;
        }

        const mediaLink = e.target.closest('.link-media[data-youtube-id]');
        if (mediaLink && appContent.contains(mediaLink)) {
            e.preventDefault();
            const videoId = mediaLink.dataset.youtubeId;
            const linkItem = mediaLink.closest('.link-item[data-link-id], .link-detail-item[data-link-id]');
            if (videoId) {
                openVideoModal(videoId, mediaLink.dataset.youtubeUrl || mediaLink.href, mediaLink.dataset.videoTitle || 'YouTube video', linkItem ? linkItem.dataset.linkId : null);
            }
        }
    });

    document.addEventListener('submit', function(e) {
        if (e.target && e.target.id === 'linksSearchForm') {
            e.preventDefault();
            loadList(1, false);
        }
    });

    if (videoModal) {
        videoModal.addEventListener('click', function(e) {
            if (e.target.closest('[data-video-close]')) {
                closeVideoModal();
            }
        });
    }

    if (videoModalMinimize) {
        videoModalMinimize.addEventListener('click', toggleVideoSize);
    }

    window.addEventListener('popstate', function(e) {
        const url = new URL(window.location.href);
        const isDetail = url.pathname.endsWith('/link.php');
        const state = normalizeListState(e.state && e.state.linksListState);
        loadUrl(url, isDetail ? 'detail' : 'links', false, {
            historyState: e.state || {},
            restoreScrollY: !isDetail && state ? state.scrollY : undefined,
            scrollToTop: isDetail
        });
    });

    updateListLinks();
});
