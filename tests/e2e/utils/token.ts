import { createHmac } from 'node:crypto';
import { wpCli } from './debug-log';

/** The token SpamGuard would have printed at `ageSeconds` ago: "{ts}.{hmac of perfda|ts with the form key}". */
export function signedToken( ageSeconds: number, key: string ): string {
	const ts = Math.floor( Date.now() / 1000 ) - ageSeconds;
	const signature = createHmac( 'sha256', key ).update( `perfda|${ ts }` ).digest( 'hex' );
	return `${ ts }.${ signature }`;
}

/** The site's form key, which signs the time token. */
export function formKey(): string {
	return wpCli( 'option get perfda_form_key' ).trim();
}
