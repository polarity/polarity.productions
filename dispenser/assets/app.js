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

    if (!appContent) return;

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

    function listUrl(page, partial) {
        const url = new URL('./index.php', window.location.href);
        const input = searchInput();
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

    function loadUrl(url, partial, pushHistory) {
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
                appContent.innerHTML = data.html;
                const input = searchInput();
                const button = clearButton();
                if (input && typeof data.search === 'string') {
                    input.value = data.search;
                }
                if (button && input) {
                    button.style.display = input.value.trim() ? 'inline-block' : 'none';
                }
                markPlayingItem();
                if (pushHistory) {
                    window.history.pushState({}, '', historyUrl);
                } else {
                    window.history.replaceState({}, '', historyUrl);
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

        const pageLink = e.target.closest('.pagination-link[href]');
        if (pageLink && appContent.contains(pageLink)) {
            e.preventDefault();
            loadUrl(pageLink.href, 'links', true);
            return;
        }

        const detailLink = e.target.closest('[data-detail-link]');
        if (detailLink && appContent.contains(detailLink)) {
            e.preventDefault();
            loadUrl(detailLink.href, 'detail', true);
            return;
        }

        const listLink = e.target.closest('[data-list-link]');
        if (listLink && appContent.contains(listLink)) {
            e.preventDefault();
            loadUrl(listLink.href, 'links', true);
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

    window.addEventListener('popstate', function() {
        const url = new URL(window.location.href);
        const isDetail = url.pathname.endsWith('/link.php');
        loadUrl(url, isDetail ? 'detail' : 'links', false);
    });
});
