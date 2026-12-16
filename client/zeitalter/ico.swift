// Zeitalter-Wappen für Windows und Linux: PNG (1024, transparent) → .ico (16–256) und PNG 256 für den Linux-Menüeintrag.
// .ico: 16, 24, 32, 48, 64, 128 als 32-Bit-BMP (BGRA, unten zuerst, leere AND-Maske), 256 als PNG (Vista+, Wine).
// swiftc -O -o ico ico.swift && ./ico <quelle.png> <ziel-ohne-endung>   → <ziel>.ico, <ziel>.png
import Foundation
import CoreGraphics
import ImageIO
import UniformTypeIdentifiers
let a = CommandLine.arguments
guard a.count == 3, let src = CGImageSourceCreateWithURL(URL(fileURLWithPath: a[1]) as CFURL, nil),
      let img = CGImageSourceCreateImageAtIndex(src, 0, nil) else { print("Aufruf: ico <quelle.png> <ziel>"); exit(1) }
let cs = CGColorSpace(name: CGColorSpace.sRGB)!
func skaliert(_ n: Int) -> (CGImage, [UInt8]) {
  var px = [UInt8](repeating: 0, count: n * n * 4)
  let ctx = CGContext(data: &px, width: n, height: n, bitsPerComponent: 8, bytesPerRow: n * 4, space: cs,
                      bitmapInfo: CGImageAlphaInfo.premultipliedLast.rawValue)!
  ctx.interpolationQuality = .high
  ctx.draw(img, in: CGRect(x: 0, y: 0, width: n, height: n))
  return (ctx.makeImage()!, px)
}
func png(_ i: CGImage) -> Data {
  let d = NSMutableData()
  let dst = CGImageDestinationCreateWithData(d, UTType.png.identifier as CFString, 1, nil)!
  CGImageDestinationAddImage(dst, i, nil); CGImageDestinationFinalize(dst); return d as Data
}
func le16(_ v: Int) -> [UInt8] { [UInt8(v & 255), UInt8((v >> 8) & 255)] }
func le32(_ v: Int) -> [UInt8] { [UInt8(v & 255), UInt8((v >> 8) & 255), UInt8((v >> 16) & 255), UInt8((v >> 24) & 255)] }
func bmp(_ n: Int, _ px: [UInt8]) -> [UInt8] {
  var b = le32(40) + le32(n) + le32(n * 2) + le16(1) + le16(32) + le32(0) + le32(0) + le32(0) + le32(0) + le32(0) + le32(0)
  for y in stride(from: n - 1, through: 0, by: -1) {          // unten zuerst
    for x in 0..<n {
      let i = (y * n + x) * 4, al = Int(px[i + 3])
      func un(_ c: UInt8) -> UInt8 { al == 0 ? 0 : UInt8(min(255, Int(c) * 255 / al)) }   // nicht vormultipliziert
      b += [un(px[i + 2]), un(px[i + 1]), un(px[i]), px[i + 3]]
    }
  }
  let maske = ((n + 31) / 32) * 4                              // AND-Maske: Zeilen auf 4 Bytes, alles 0
  b += [UInt8](repeating: 0, count: maske * n)
  return b
}
let groessen = [16, 24, 32, 48, 64, 128, 256]
var bilder: [[UInt8]] = []
for n in groessen {
  let (i, px) = skaliert(n)
  bilder.append(n == 256 ? [UInt8](png(i)) : bmp(n, px))
  if n == 256 { try! png(i).write(to: URL(fileURLWithPath: a[2] + ".png")) }
}
var ico = le16(0) + le16(1) + le16(groessen.count)
var off = 6 + 16 * groessen.count
for (k, n) in groessen.enumerated() {
  ico += [UInt8(n == 256 ? 0 : n), UInt8(n == 256 ? 0 : n), 0, 0] + le16(1) + le16(32) + le32(bilder[k].count) + le32(off)
  off += bilder[k].count
}
for b in bilder { ico += b }
try! Data(ico).write(to: URL(fileURLWithPath: a[2] + ".ico"))
print("geschrieben:", a[2] + ".ico", ico.count, "Bytes;", a[2] + ".png")
