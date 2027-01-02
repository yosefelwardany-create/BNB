/** Whether a "#rrggbb" colour reads as green, lime and teal-green included. */
export function isGreen(hex: string): boolean {
  const [red = 0, green = 0, blue = 0] = [1, 3, 5].map((at) => parseInt(hex.slice(at, at + 2), 16) / 255)
  const most = Math.max(red, green, blue)
  const spread = most - Math.min(red, green, blue)
  // Too grey to read as any colour.
  if (spread < 0.08) return false

  const hue =
    most === red ? ((green - blue) / spread + 6) % 6 : most === green ? (blue - red) / spread + 2 : (red - green) / spread + 4

  return hue * 60 >= 62 && hue * 60 <= 178
}
