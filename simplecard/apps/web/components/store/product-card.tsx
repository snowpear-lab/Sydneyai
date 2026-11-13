"use client"

import Link from "next/link"
import { ArrowUpRight, Sparkles } from "lucide-react"
import type { ProductCard as ProductCardType } from "@/types"
import { useLocale } from "@/lib/context"
import { getCurrencySymbol } from "@/lib/utils"

export function ProductCard({ product }: { product: ProductCardType }) {
  const { t } = useLocale()
  return (
    <article className="sydney-product">
      <Link href={`/product/${product.id}`} className="sydney-product-image">
        {product.cover_url ? <img src={product.cover_url} alt={product.title} /> : <span className="sydney-product-placeholder"><Sparkles size={38} strokeWidth={1} /></span>}
        <span className="sydney-product-arrow"><ArrowUpRight size={18} /></span>
      </Link>
      <div className="sydney-product-content">
        <div className="sydney-product-meta"><span>{product.delivery_type !== "MANUAL" ? t("home.instantDelivery") : "DIGITAL GOODS"}</span><span>{t("home.stock")} {product.stock_available}</span></div>
        <Link href={`/product/${product.id}`}><h3>{product.title}</h3></Link>
        <div className="sydney-product-bottom"><span>{getCurrencySymbol(product.currency)}{product.base_price.toFixed(2)} {product.has_specs && <small>{t("home.startFrom")}</small>}</span><Link href={`/product/${product.id}`}>{t("product.buyNow")} <ArrowUpRight size={15} /></Link></div>
      </div>
    </article>
  )
}
