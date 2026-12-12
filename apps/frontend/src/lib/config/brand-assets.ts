/** Static brand files under `static/logos/`. Wordmarks are PNG (`Horizontal Lockup.png`, etc.), not `logo-type.svg`. */
export const BRAND_ASSETS = {
	/** Horizontal wordmark PNG — same asset as any former `logo-type.svg` usage */
	horizontalLockup: encodeURI('/logos/Horizontal Lockup.png'),
	/** Centered / stacked placements (e.g. invitation, verification) */
	verticalLockup: encodeURI('/logos/Vertical Lockup.png'),
	/** Favicon, PWA icons, small marks */
	brandmark: encodeURI('/logos/Brandmark.png'),

	horizontalLockupWhite: encodeURI('/logos/horizontal-lockup-white.png'),
	verticalLockupWhite: encodeURI('/logos/Untitled-3-white.png'),
	brandmarkWhite: encodeURI('/logos/align-2x-2-white.png'),
} as const;
