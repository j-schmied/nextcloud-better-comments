/**
 * Adds a review button and panel to the Nextcloud Viewer.
 * Plain script on purpose: there is no build step.
 */
(function() {
	'use strict'

	const APP = 'better_comments'
	const NAME_KEY = APP + '.guestName'
	const ICON = '<svg viewBox="0 0 24 24" width="22" height="22" aria-hidden="true"><path fill="currentColor" d="M4 3a2 2 0 0 0-2 2v12a2 2 0 0 0 2 2h4v3l4.5-3H20a2 2 0 0 0 2-2V5a2 2 0 0 0-2-2H4zm3 5h10v2H7V8zm0 4h7v2H7v-2z"/></svg>'

	const viewer = window.OCA?.Viewer
	if (!viewer) {
		return
	}

	const shareToken = window.OCP.InitialState.loadState('files_sharing', 'sharingToken', null)
	const baseUrl = OC.generateUrl(shareToken ? '/apps/{app}/s/{shareToken}' : '/apps/{app}', { app: APP, shareToken })
	const commentsUrl = baseUrl + '/comments'

	/** The review of the file currently shown, replaced whenever the Viewer shows another one */
	let review = null

	/** Kept while switching between files */
	let showDone = false

	// The Viewer has no events for "file shown", but callers go through open()
	const open = viewer.open
	viewer.open = function(options = {}) {
		const showAfter = (callback) => (fileInfo) => {
			callback?.(fileInfo)
			show(fileInfo.filename ?? fileInfo.path, fileInfo)
		}
		open.call(this, { ...options, onPrev: showAfter(options.onPrev), onNext: showAfter(options.onNext) })
		// After paging, the Files app opens the file that is already shown once more
		const path = options.path ?? options.fileInfo?.filename
		const shown = review?.path === relative(path) && document.querySelector('#viewer.modal-mask')
		if (!this.el && !shown) {
			show(path, options.fileInfo)
		}
	}

	// Except for "save as" in the image editor, which switches to the new file by itself
	window._nc_event_bus?.subscribe('editor:file:created', (source) => {
		const path = source.split('/files/' + OC.getCurrentUser().uid + '/')[1]
		if (path) {
			// The Viewer encodes the folder but not the file name
			const name = path.lastIndexOf('/') + 1
			show('/' + decodeURIComponent(path.slice(0, name)) + path.slice(name))
		}
	})

	async function request(method, url, body) {
		const response = await fetch(url, {
			method,
			headers: { requesttoken: OC.requestToken, Accept: 'application/json', 'Content-Type': 'application/json' },
			body: body && JSON.stringify(body),
		})
		if (!response.ok) {
			throw Object.assign(new Error(response.statusText), { status: response.status })
		}
		return response.json()
	}

	/** The Viewer loads its dialog lazily */
	async function viewerDialog() {
		for (let i = 0; i < 100; i++) {
			const dialog = document.querySelector('#viewer.modal-mask')
			if (dialog) {
				return dialog
			}
			await new Promise((resolve) => setTimeout(resolve, 100))
		}
		throw new Error('Viewer did not open')
	}

	async function show(path, fileInfo) {
		path = relative(path)
		const keepOpen = review?.root.isConnected && !review.panel.hidden
		review?.root.remove()
		review?.markers.remove()
		const current = review = createReview(path, versionOf(fileInfo))
		try {
			await current.load()
			const dialog = await viewerDialog()
			if (review === current) {
				dialog.append(current.root)
				current.toggle(Boolean(keepOpen), false)
				current.placeMarkers()
			}
		} catch (error) {
			// Not a media file, or no access to its comments: no button
			console.debug('[' + APP + '] no review for this file', error)
		}
	}

	/** The Photos app passes DAV paths */
	function relative(path) {
		const root = '/files/' + OC.getCurrentUser().uid + '/'
		return path?.startsWith(root) ? path.slice(root.length - 1) : path
	}

	/**
	 * Like StatusService::version(). The Viewer may show an older version than the server has.
	 * The Photos app knows the time only, recipients of a single shared file no upload time.
	 */
	function versionOf(fileInfo) {
		const modified = fileInfo?.lastmod ?? fileInfo?.mtime
		const seconds = typeof modified === 'number' ? NaN : Date.parse(modified) / 1000
		return seconds ? seconds + ':' + (fileInfo.size === undefined ? '' : fileInfo.size + ':' + (fileInfo.uploadTime || '')) : ''
	}

	const authorOf = ({ author, guest }) => author + (guest ? ' (' + t(APP, 'Guest') + ')' : '')

	function el(tag, props = {}, ...children) {
		const node = Object.assign(document.createElement(tag), props)
		node.append(...children)
		return node
	}

	function timecode(seconds) {
		const pad = (n) => String(n).padStart(2, '0')
		const hours = Math.floor(seconds / 3600)
		return (hours ? hours + ':' : '') + pad(Math.floor(seconds / 60) % 60) + ':' + pad(seconds % 60)
	}

	function createReview(path, version) {
		let timed = false
		let comments = []
		/** The comment being replied to, if any */
		let replyTo = null

		const media = () => document.querySelector('#viewer .viewer__file--active :is(video, audio), #viewer :is(video, audio).viewer__file--active')
		// The Viewer rewinds media that has played to the end
		let endedAt = 0
		const position = () => Math.floor(media()?.currentTime || endedAt)

		const count = el('span', { className: 'better-comments__count' })
		const button = el('button', { type: 'button', className: 'better-comments__button', innerHTML: ICON })
		button.append(count)

		const verdict = el('p', { className: 'better-comments__verdict', role: 'status' })
		const approve = el('button', { type: 'button', textContent: t(APP, 'Approve') })
		const requestChanges = el('button', { type: 'button', textContent: t(APP, 'Request changes') })
		const status = el('div', { className: 'better-comments__status', tabIndex: -1, role: 'group', ariaLabel: t(APP, 'Status') },
			verdict,
			el('div', {}, approve, requestChanges),
		)

		const list = el('ul', { className: 'better-comments__list' })
		const filterBox = el('input', { type: 'checkbox', checked: showDone })
		const filterLabel = el('span')
		const filter = el('label', { className: 'better-comments__filter', hidden: true }, filterBox, filterLabel)
		const exportCsv = el('button', { type: 'button', className: 'better-comments__link', textContent: 'CSV', title: t(APP, 'Table for Excel, Numbers and others') })
		const exportEdl = el('button', { type: 'button', className: 'better-comments__link', textContent: 'EDL', title: t(APP, 'Markers for DaVinci Resolve'), hidden: true })
		const exportFcpxml = el('button', { type: 'button', className: 'better-comments__link', textContent: 'FCPXML', title: t(APP, 'Markers for Final Cut Pro'), hidden: true })
		const tools = el('div', { className: 'better-comments__tools' },
			filter,
			el('div', { className: 'better-comments__export', role: 'group', ariaLabel: t(APP, 'Export') }, t(APP, 'Export') + ':', exportCsv, exportEdl, exportFcpxml),
		)
		const error = el('p', { className: 'better-comments__error', role: 'alert', hidden: true })
		const name = el('input', {
			type: 'text',
			maxLength: 64,
			required: true,
			autocomplete: 'name',
			placeholder: t(APP, 'Your name'),
			ariaLabel: t(APP, 'Your name'),
			value: localStorage.getItem(NAME_KEY) ?? '',
		})
		const text = el('textarea', {
			rows: 3,
			maxLength: 900,
			required: true,
			placeholder: t(APP, 'Write a comment …'),
			ariaLabel: t(APP, 'Write a comment …'),
		})
		const time = el('span', { className: 'better-comments__time', hidden: true })
		const submit = el('button', { type: 'submit', className: 'primary', textContent: t(APP, 'Send') })
		const hint = el('p', { id: 'better-comments-hint', className: 'better-comments__hint' })
		text.setAttribute('aria-describedby', hint.id)
		const replyName = el('strong')
		const cancelReply = el('button', { type: 'button', className: 'better-comments__link', textContent: t(APP, 'Cancel reply') })
		const reply = el('div', { className: 'better-comments__reply-to', hidden: true }, el('span', {}, t(APP, 'Reply to') + ' ', replyName), cancelReply)
		const form = el('form', { className: 'better-comments__form' },
			name,
			reply,
			text,
			error,
			el('div', { className: 'better-comments__actions' }, time, submit),
			hint,
		)
		const close = el('button', { type: 'button', className: 'better-comments__close', textContent: '×', ariaLabel: t(APP, 'Close comments') })
		// Focusable, so that the next key after a click on it does not go to the Viewer. Safari never focuses buttons
		const panel = el('section', { id: 'better-comments-panel', className: 'better-comments__panel', tabIndex: -1, hidden: true, ariaLabel: t(APP, 'Comments') },
			el('header', {}, el('h2', { textContent: t(APP, 'Comments') }), close),
			status,
			tools,
			list,
			form,
		)
		const root = el('div', { className: 'better-comments' }, panel, button)
		button.setAttribute('aria-controls', panel.id)
		// For the pointer only, the list offers the same to keyboards and screen readers
		const markers = el('div', { className: 'better-comments__markers', ariaHidden: 'true' })

		function toggle(visible, focus = true) {
			panel.hidden = !visible
			button.setAttribute('aria-expanded', String(visible))
			showTime()
			// The Viewer sizes media with JavaScript
			window.dispatchEvent(new Event('resize'))
			if (focus) {
				(visible ? (name.isConnected && !name.value ? name : text) : button).focus()
			}
		}

		function jumpTo(seconds) {
			const player = media()
			if (player) {
				player.pause()
				player.currentTime = seconds
				stopSlideshow()
			}
		}

		/**
		 * A running slideshow would switch the file and discard the draft.
		 * Pausing a video restarts it in Nextcloud 35, so stop it after that
		 */
		function stopSlideshow() {
			setTimeout(() => document.querySelector('#viewer .play-pause-icons__pause')?.closest('button').click(), 100)
		}

		/** Opening the panel moves the player, so the second click of a double click would hit something else */
		function ignoreSecondClick() {
			const options = { capture: true, signal: AbortSignal.timeout(1000) }
			for (const type of ['mousedown', 'mouseup', 'click', 'dblclick']) {
				document.addEventListener(type, (event) => {
					// Not the click that stops the slideshow
					if (event.isTrusted && event.detail > 1) {
						event.preventDefault()
						event.stopPropagation()
					}
				}, options)
			}
		}

		/** One marker for all comments at the same position */
		function renderMarkers(visible) {
			const positions = new Set(visible.map((comment) => comment.position).filter((position) => position !== null))
			markers.replaceChildren(...[...positions].map((position) => {
				const here = visible.filter((comment) => comment.position === position)
				const marker = el('span', {
					className: here.every((comment) => comment.done) ? 'better-comments__done' : '',
					// One line each, or a guest could add lines that look like comments of others
					title: here.map((comment) => authorOf(comment) + ': ' + comment.text.replace(/\s+/g, ' ')).join('\n'),
				})
				marker.dataset.position = position
				marker.addEventListener('click', () => {
					jumpTo(position)
					// The player has a fullscreen mode without the panel, the Viewer has one with it
					if (document.fullscreenElement?.contains(root) ?? true) {
						ignoreSecondClick()
						toggle(true, false)
						// With many replies, the browser would scroll to the middle of the thread
						const item = list.children[visible.indexOf(here[0])]
						item.focus({ preventScroll: true })
						item.scrollIntoView()
					}
				})
				return marker
			}))
			placeMarkers()
		}

		/** The player builds its controls late, and it knows the duration even later */
		function placeMarkers() {
			// Late answers for the previous file must not mark the current one
			if (review.markers !== markers) {
				return
			}
			const player = media()
			const progress = player?.closest('.plyr')?.querySelector('.plyr__progress')
			if (progress && markers.parentNode !== progress) {
				progress.append(markers)
			}
			for (const marker of markers.children) {
				const share = marker.dataset.position / player?.duration
				// The file may have been longer when the comment was written.
				// Recordings from browsers have an infinite duration
				marker.hidden = !(share <= 1 && Number.isFinite(player.duration))
				marker.style.left = share * 100 + '%'
			}
		}

		function setReplyTo(comment) {
			replyTo = comment
			reply.hidden = !comment
			replyName.textContent = comment ? authorOf(comment) : ''
			text.ariaLabel = comment ? t(APP, 'Reply to') + ' ' + authorOf(comment) : t(APP, 'Write a comment …')
			// Replies belong to the position of their comment
			time.hidden = !timed || Boolean(comment)
			hint.textContent = comment?.internal
				? t(APP, 'Visible to accounts with access to this file, but not to visitors of public links.')
				: t(APP, 'Visible to everyone with access to this file, including visitors of public links.')
		}

		function showTime() {
			time.textContent = timecode(position())
		}

		function showError(message) {
			error.textContent = message
			error.hidden = !message
			// On small screens the whole panel scrolls and the message can be far from the button
			error.scrollIntoView({ block: 'nearest' })
		}

		/** Who and when, for comments and decisions */
		function renderMeta({ author, guest, createdAt, done }) {
			return el('span', { className: 'better-comments__meta' },
				el('strong', { textContent: author }),
				guest ? el('span', { textContent: t(APP, 'Guest') }) : '',
				done ? el('span', { textContent: '✓ ' + t(APP, 'Done') }) : '',
				el('time', {
					dateTime: createdAt,
					textContent: new Date(createdAt).toLocaleString(document.documentElement.lang || undefined, { dateStyle: 'short', timeStyle: 'short' }),
				}),
			)
		}

		function renderStatus(decision) {
			const approved = decision?.status === 'approved'
			const content = el('p', {}, ...decision ? [
				el('strong', {
					className: approved ? 'better-comments__approved' : 'better-comments__changes',
					textContent: approved ? '✓ ' + t(APP, 'Approved') : t(APP, 'Changes requested'),
				}),
				renderMeta(decision),
			] : [])
			// Screen readers announce every change, so only touch it for a new decision
			if (content.innerHTML !== verdict.innerHTML) {
				verdict.replaceChildren(...content.childNodes)
			}
			approve.disabled = approved
			requestChanges.disabled = Boolean(decision) && !approved
		}

		async function decide(event, value) {
			// A double click must not confirm twice, and guests need a name
			if (event.detail > 1 || (name.isConnected && !name.reportValidity())
				|| (value === 'approved' && !window.confirm(t(APP, 'Approve this file?')))) {
				return
			}
			// Disabled buttons lose the focus, and the Viewer would get the next key
			status.focus()
			const before = [approve.disabled, requestChanges.disabled]
			approve.disabled = requestChanges.disabled = true
			showError('')
			try {
				await request('PUT', baseUrl + '/status', { path, status: value, version, ...guestName() })
				rememberName()
				await load()
			} catch (failure) {
				[approve.disabled, requestChanges.disabled] = before
				showError({
					409: t(APP, 'The file has changed in the meantime. Please open it again.'),
					429: tooMany,
				}[failure.status] ?? t(APP, 'The status could not be changed.'))
			}
		}

		const tooMany = t(APP, 'Too many requests in a short time. Please wait a minute.')
		const guestName = () => name.isConnected && { name: name.value }

		function rememberName() {
			if (name.isConnected) {
				localStorage.setItem(NAME_KEY, name.value)
			}
		}

		function renderComment(comment, parent = null) {
			const item = el('li', { tabIndex: -1, className: comment.done ? 'better-comments__done' : '' }, renderMeta(comment))
			// Replies have the position of their comment
			if (comment.position !== null && comment.position !== parent?.position) {
				const jump = el('button', {
					type: 'button',
					className: 'better-comments__time',
					textContent: comment.timecode,
					title: t(APP, 'Jump to this position'),
				})
				jump.addEventListener('click', () => jumpTo(comment.position))
				item.append(jump)
			}
			item.append(el('p', { textContent: comment.text }))
			const actions = el('div', { className: 'better-comments__links' })
			const addAction = (label, action, failed) => {
				const link = el('button', { type: 'button', className: 'better-comments__link', textContent: label })
				link.addEventListener('click', async (event) => {
					// After the first click of a double click, the next comment may be under the pointer
					if (event.detail > 1) {
						return
					}
					try {
						if (await action() === false) {
							return
						}
						showError('')
						await load()
					} catch {
						showError(failed)
					}
				})
				actions.append(link)
			}
			if (!comment.replyTo && !comment.done) {
				const link = el('button', { type: 'button', className: 'better-comments__link', textContent: t(APP, 'Reply') })
				link.addEventListener('click', () => {
					showError('')
					setReplyTo(comment)
					text.focus()
				})
				actions.append(link)
			}
			if (comment.canSetDone) {
				addAction(comment.done ? t(APP, 'Reopen') : t(APP, 'Mark as done'),
					() => request('PUT', commentsUrl + '/' + comment.id, { done: !comment.done }),
					t(APP, 'The comment could not be changed.'))
			}
			if (comment.canDelete) {
				addAction(t(APP, 'Delete'),
					async () => window.confirm(t(APP, 'Delete this comment?')) && request('DELETE', commentsUrl + '/' + comment.id),
					t(APP, 'The comment could not be deleted.'))
			}
			item.append(actions)
			const replies = comments.filter((other) => other.replyTo === comment.id)
			if (replies.length) {
				item.append(el('ul', { className: 'better-comments__replies' }, ...replies.map((other) => renderComment(other, comment))))
			}
			return item
		}

		/** Whatever the list shows, after a look for new comments */
		async function download(event, build, extension) {
			if (event.detail > 1) {
				return
			}
			showError('')
			try {
				await load()
				const threads = visibleThreads()
					.map((comment) => ({ comment, replies: comments.filter((other) => other.replyTo === comment.id) }))
				// Links to a single file have no path
				const title = path?.split('/').pop() || t(APP, 'Comments')
				const content = threads.length ? build(threads, title) : ''
				if (!content) {
					// Unless load() has just warned about the draft of a reply
					if (error.hidden) {
						showError(t(APP, 'There is nothing to export.'))
					}
					return
				}
				const url = URL.createObjectURL(new Blob([content]))
				el('a', { href: url, download: title + extension }).click()
				setTimeout(() => URL.revokeObjectURL(url), 60000)
			} catch {
				showError(t(APP, 'The comments could not be exported.'))
			}
		}

		const visibleThreads = () => comments.filter((comment) => !comment.replyTo && (showDone || !comment.done))

		function render() {
			const threads = comments.filter((comment) => !comment.replyTo)
			const open = threads.filter((comment) => !comment.done)
			const visible = visibleThreads()
			if (!threads.some((comment) => comment.id === replyTo?.id)) {
				// A draft may have been meant for accounts only
				if (replyTo && text.value.trim()) {
					showError(t(APP, 'The comment you are replying to was deleted. Your text will be sent as a new comment.'))
				}
				setReplyTo(null)
			}
			const focused = [...list.children].findIndex((item) => item.contains(document.activeElement))
			list.replaceChildren(...visible.map((comment) => renderComment(comment)))
			if (!visible.length) {
				list.append(el('li', {
					tabIndex: -1,
					className: 'better-comments__empty',
					textContent: threads.length ? t(APP, 'No open comments') : t(APP, 'No comments yet'),
				}))
			}
			if (focused !== -1) {
				// Otherwise the Viewer would get the next key, and Delete deletes the file.
				// Not the button, or a held Enter key would go through all comments
				(list.children[focused] ?? list.lastElementChild).focus()
			}
			renderMarkers(visible)
			filter.hidden = open.length === threads.length
			filterLabel.textContent = t(APP, 'Show done ({count})', { count: threads.length - open.length })
			count.textContent = open.length || ''
			button.ariaLabel = n(APP, '%n open comment', '%n open comments', open.length)
		}

		async function load() {
			const data = await request('GET', commentsUrl + '?path=' + encodeURIComponent(path))
			timed = data.timed
			exportEdl.hidden = exportFcpxml.hidden = !timed
			if (data.me !== null) {
				name.replaceWith(el('p', { className: 'better-comments__hint' }, t(APP, 'Commenting as') + ' ', el('strong', { textContent: data.me })))
			}
			comments = data.comments
			// Complete it once. After that it stays, also when the comments are loaded again
			if (data.version.startsWith(version)) {
				version = data.version
			}
			renderStatus(version === data.version ? data.status : null)
			render()
			button.title = t(APP, 'Comments')
		}

		button.addEventListener('click', () => toggle(panel.hidden))
		close.addEventListener('click', () => toggle(false))
		cancelReply.addEventListener('click', () => {
			setReplyTo(null)
			text.focus()
		})
		approve.addEventListener('click', (event) => decide(event, 'approved'))
		requestChanges.addEventListener('click', (event) => decide(event, 'changes_requested'))
		exportCsv.addEventListener('click', (event) => download(event, (threads) => window.OCA.BetterComments.csv(threads, navigator.language), '.csv'))
		exportEdl.addEventListener('click', (event) => download(event, window.OCA.BetterComments.edl, '.edl'))
		exportFcpxml.addEventListener('click', (event) => download(event, window.OCA.BetterComments.fcpxml, '.fcpxml'))
		// Holding Enter would download again and again
		tools.addEventListener('keydown', (event) => event.key === 'Enter' && event.repeat && event.preventDefault())
		filterBox.addEventListener('change', () => {
			showDone = filterBox.checked
			render()
		})
		form.addEventListener('focusin', () => {
			// Freeze the position the comment is about
			if (timed) {
				media()?.pause()
			}
			stopSlideshow()
		})

		// The second click of a double click would skip the warning about a deleted comment
		submit.addEventListener('click', (event) => event.detail > 1 && event.preventDefault())
		form.addEventListener('submit', async (event) => {
			event.preventDefault()
			submit.disabled = true
			showError('')
			const sent = { text: text.value, replyTo }
			try {
				await request('POST', commentsUrl, {
					path,
					text: sent.text,
					position: timed ? position() : null,
					replyTo: replyTo?.id,
					...guestName(),
				})
				rememberName()
				// The next comment may have been started while this one was sent.
				// It keeps its target, or a text meant for accounts only would become public
				if (text.value === sent.text) {
					text.value = ''
					if (replyTo === sent.replyTo) {
						setReplyTo(null)
					}
				}
				await load()
			} catch (failure) {
				showError(failure.status === 429
					? tooMany
					: t(APP, 'The comment could not be saved.'))
				if (failure.status === 404 && replyTo) {
					await load().catch(() => {})
				}
			} finally {
				submit.disabled = false
			}
		})

		// The Viewer reacts to arrow keys, Delete (deletes the file!) and swipes
		for (const type of ['keydown', 'keyup', 'touchstart', 'touchmove', 'touchend', 'pointerdown', 'mousedown', 'wheel']) {
			root.addEventListener(type, (event) => panel.hidden || event.stopPropagation())
		}
		root.addEventListener('keydown', (event) => {
			if (event.key === 'Escape' && !panel.hidden) {
				toggle(false)
			}
		})

		const setEnded = (seconds) => {
			endedAt = seconds
		}

		return { path, root, panel, markers, load, toggle, showTime, placeMarkers, setEnded }
	}

	// Media events do not bubble, but they can be captured
	document.addEventListener('ended', (event) => {
		// The player (Plyr) sends events of the same name from its container
		if (event.target instanceof HTMLMediaElement) {
			review?.setEnded(event.target.currentTime)
		}
	}, true)
	for (const type of ['play', 'seeking']) {
		document.addEventListener(type, () => review?.setEnded(0), true)
	}
	for (const type of ['timeupdate', 'seeking']) {
		document.addEventListener(type, () => review?.showTime(), true)
	}
	for (const type of ['ready', 'loadedmetadata', 'durationchange', 'canplay', 'play']) {
		document.addEventListener(type, () => review?.placeMarkers(), true)
	}
})()
