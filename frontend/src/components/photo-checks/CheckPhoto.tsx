import { useState } from 'react'
import { ImageOff } from 'lucide-react'
import type { Picture } from '@/api/photoChecks'

/**
 * One photo. Its link is signed afresh on every answer, and the screen asks
 * every few seconds: the first link is kept for as long as it is the same
 * photo, so the picture is loaded once and does not flicker.
 */
export function CheckPhoto({ picture, alt }: { picture: Picture | null; alt: string }) {
  return picture === null ? <Missing alt={alt} /> : <Loaded key={picture.id} picture={picture} alt={alt} />
}

function Loaded({ picture, alt }: { picture: Picture; alt: string }) {
  const [url, setUrl] = useState(picture.url)
  const [failed, setFailed] = useState(false)

  if (url === null || failed) return <Missing alt={alt} />

  return (
    <a className="pc-photo" href={picture.url ?? url} target="_blank" rel="noreferrer">
      <img
        src={url}
        alt={alt}
        width={picture.width ?? undefined}
        height={picture.height ?? undefined}
        loading="lazy"
        onError={() => {
          // An hour old and expired: try the newest link once.
          if (picture.url !== null && picture.url !== url) setUrl(picture.url)
          else setFailed(true)
        }}
      />
    </a>
  )
}

function Missing({ alt }: { alt: string }) {
  return (
    <div className="pc-photo pc-photo--missing" role="img" aria-label={`${alt}: no photo`}>
      <ImageOff size={20} aria-hidden />
      <span className="small">No photo</span>
    </div>
  )
}
