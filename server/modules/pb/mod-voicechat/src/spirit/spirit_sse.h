// Die dekompilierten SPIRIT-Quellen benutzen vier skalare SSE-Befehle. Auf x86 kommen sie aus
// <xmmintrin.h>, auf ARM (Apple Silicon, arm64-Docker) aus diesem Ersatz mit gleichem Ergebnis.
#ifndef MOD_VOICECHAT_SPIRIT_SSE_H
#define MOD_VOICECHAT_SPIRIT_SSE_H

#if defined(__x86_64__) || defined(__i386__) || defined(_M_X64) || defined(_M_IX86)
#include <xmmintrin.h>
#else
#include <cmath>
#include <cstdint>

struct SpiritScalar
{
    float value;
};

inline SpiritScalar _mm_set_ss(float value) { return { value }; }
inline SpiritScalar _mm_rsqrt_ss(SpiritScalar a) { return { 1.0f / std::sqrt(a.value) }; }
inline float _mm_cvtss_f32(SpiritScalar a) { return a.value; }

// x86 rundet zur nächsten geraden Zahl und liefert INT32_MIN außerhalb des Wertebereichs
inline int32_t _mm_cvtss_si32(SpiritScalar a)
{
    if (!(a.value >= -2147483648.0f && a.value < 2147483648.0f))
        return INT32_MIN;
    return static_cast<int32_t>(std::nearbyint(a.value));
}
#endif

#endif
