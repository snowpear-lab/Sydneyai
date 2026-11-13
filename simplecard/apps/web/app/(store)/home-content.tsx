"use client"

import { useMemo, useState } from "react"
import { ArrowDownRight, ArrowRight, ArrowUpRight, Compass, Search, Sparkles } from "lucide-react"
import { useLocale, useSearch } from "@/lib/context"
import { ProductCard } from "@/components/store/product-card"
import { cn } from "@/lib/utils"
import type { ProductCard as ProductCardType, Category } from "@/types"

interface HomeContentProps {
  products: ProductCardType[]
  categories: Category[]
  siteSlogan: string
  siteDescription: string
}

export function HomeContent({ products, categories, siteSlogan, siteDescription }: HomeContentProps) {
  const { t, locale } = useLocale()
  const { searchQuery, sortBy, inStockOnly, priceMin, priceMax } = useSearch()
  const [selectedCategory, setSelectedCategory] = useState<string | null>(null)
  const zh = locale === "zh"

  const filteredProducts = useMemo(() => {
    let result = [...products]
    if (selectedCategory) result = result.filter((product) => product.category_id === selectedCategory)
    if (searchQuery.trim()) result = result.filter((product) => product.title.toLowerCase().includes(searchQuery.trim().toLowerCase()))
    if (inStockOnly) result = result.filter((product) => product.stock_available > 0)
    const min = Number.parseFloat(priceMin)
    const max = Number.parseFloat(priceMax)
    if (!Number.isNaN(min)) result = result.filter((product) => product.base_price >= min)
    if (!Number.isNaN(max)) result = result.filter((product) => product.base_price <= max)
    switch (sortBy) {
      case "hot":
        result.sort((a, b) => ((b.sales_count ?? 0) + (b.initial_sales ?? 0)) - ((a.sales_count ?? 0) + (a.initial_sales ?? 0)))
        break
      case "price_low":
        result.sort((a, b) => a.base_price - b.base_price)
        break
      case "price_high":
        result.sort((a, b) => b.base_price - a.base_price)
        break
      case "new":
        result.sort((a, b) => new Date(b.created_at ?? 0).getTime() - new Date(a.created_at ?? 0).getTime())
    }
    return result
  }, [products, selectedCategory, searchQuery, sortBy, inStockOnly, priceMin, priceMax])

  return (
    <div className="sydney-home">
      <section className="sydney-hero">
        <div className="sydney-hero-copy">
          <div className="sydney-eyebrow"><span /> SYDNEY AI / DIGITAL GOODS</div>
          <h1>{siteSlogan || (zh ? "让好用的 AI，触手可及。" : "Make space for better ideas.")}</h1>
          <p>{siteDescription || (zh ? "探索适合你的 AI 工具，让灵感、工作与创造自由发生。" : "Find AI tools for your next great idea.")}</p>
          <a href="#catalog" className="sydney-cta">{zh ? "探索全部商品" : "Explore products"} <ArrowUpRight size={17} /></a>
          <div className="sydney-hero-foot"><span>CURATED FOR YOUR NEXT IDEA</span><ArrowDownRight size={16} /></div>
        </div>
        <div className="sydney-art" aria-hidden="true">
          <div className="sydney-art-grid" />
          <div className="sydney-orbit sydney-orbit-one" />
          <div className="sydney-orbit sydney-orbit-two" />
          <div className="sydney-sphere"><Sparkles size={58} strokeWidth={1} /></div>
          <span className="sydney-art-label">A LITTLE MORE<br />POSSIBLE.</span>
          <span className="sydney-art-index">01 — 03</span>
        </div>
      </section>
      <div className="sydney-strip"><span>LESS ROUTINE, MORE POSSIBILITY</span><Sparkles size={15} /><span>YOUR CREATIVE COMPANION</span><Sparkles size={15} /><span>MADE FOR CURIOUS MINDS</span></div>
      <section id="catalog" className="sydney-catalog">
        <div className="sydney-section-heading">
          <div><div className="sydney-section-kicker"><span>01 /</span> THE COLLECTION</div><h2>{zh ? "发现你的 AI 工具" : "Find your AI tools"}</h2><p>{zh ? "一点新工具，一点新灵感。找到适合你的那一个。" : "A little inspiration for what comes next."}</p></div>
          <div className="sydney-count"><span>{String(filteredProducts.length).padStart(2, "0")}</span> {zh ? "件商品" : "PRODUCTS"} <ArrowDownRight size={18} /></div>
        </div>
        <div className="sydney-categories">
          <button onClick={() => setSelectedCategory(null)} aria-pressed={selectedCategory === null} className={cn("sydney-category", selectedCategory === null && "active")}>{t("home.allCategories")}</button>
          {categories.map((category) => <button key={category.id} onClick={() => setSelectedCategory(category.id === selectedCategory ? null : category.id)} aria-pressed={selectedCategory === category.id} className={cn("sydney-category", selectedCategory === category.id && "active")}>{category.name}</button>)}
        </div>
        {filteredProducts.length ? (
          <div className="grid grid-cols-1 gap-5 sm:grid-cols-2 lg:grid-cols-3">{filteredProducts.map((product) => <ProductCard key={product.id} product={product} />)}</div>
        ) : (
          <div className="sydney-empty"><div className="sydney-empty-icon">{searchQuery || selectedCategory ? <Search size={25} /> : <Compass size={26} />}</div><h3>{t("home.noProducts")}</h3><p>{zh ? "商品正在准备中，欢迎稍后再来看看。" : "Check back soon for new products."}</p></div>
        )}
      </section>
      <section className="sydney-note"><div><span>THE SYDNEY NOTE</span><h2>{zh ? "为每一个好奇的想法，" : "For every curious idea,"}<br />{zh ? "留一点空间。" : "make a little space."}</h2></div><a href="/order/query">{zh ? "查询我的订单" : "Track your order"} <ArrowRight size={17} /></a></section>
    </div>
  )
}
