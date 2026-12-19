/** Booking channel names are distinct from the integration transporting them. */
export function channelLabel(channel: string | null | undefined): string {
  const labels: Record<string, string> = {
    airbnb: 'Airbnb', 'booking.com': 'Booking.com', booking: 'Booking.com',
    booking_com: 'Booking.com', bookingcom: 'Booking.com',
    google_vacation_rentals: 'Google Vacation Rentals',
    vrbo: 'Vrbo', expedia: 'Expedia', agoda: 'Agoda', direct: 'Direct booking',
    website: 'Website', channel_manager: 'Channel manager',
    hostex: 'Channel manager', channex: 'Channel manager',
    whatsapp: 'WhatsApp',
  }
  return channel ? labels[channel] ?? channel.replaceAll('_', ' ') : 'Booking channel'
}
