import en from './en';
import pl from './pl';

export function words(locale: string) {
    return locale === 'pl' ? pl : en;
}
