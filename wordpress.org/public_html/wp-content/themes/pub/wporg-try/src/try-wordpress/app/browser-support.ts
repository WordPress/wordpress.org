export function canRunPlayground(): boolean {
	const ua = navigator.userAgent;
	// The same test playground.wordpress.net uses: Safari and the other iOS browsers name
	// themselves in the user agent, and an app's WKWebView doesn't.
	const isIOS =
		/iPad|iPhone|iPod/.test( ua ) ||
		( navigator.platform === 'MacIntel' &&
			navigator.maxTouchPoints > 1 &&
			/Mobile\//.test( ua ) );
	const inApp = isIOS && ! /Version\/|CriOS\/|FxiOS\//.test( ua );
	return ! inApp && 'serviceWorker' in navigator;
}
