/** A browser, used only to test the screens, gets no alerts. */
export type AlertState = 'on' | 'ask' | 'blocked'

export const connectAlerts = async (): Promise<AlertState> => 'on'
export const disconnectAlerts = () => undefined
export const useTappedAlert = () => null
export const placeOf = () => undefined
